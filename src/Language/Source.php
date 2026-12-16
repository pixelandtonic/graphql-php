<?php

declare(strict_types=1);

namespace GraphQL\Language;

use GraphQL\Utils\Utils;
use function count;
use function end;
use function intdiv;
use function is_string;
use function max;
use function mb_check_encoding;
use function mb_convert_encoding;
use function mb_strlen;
use function mb_substitute_character;
use function mb_substr;
use function min;
use function preg_match;
use function strcspn;
use function strlen;
use function strrev;
use function substr;
use function substr_count;
use const PREG_OFFSET_CAPTURE;

class Source
{
    /** @var string */
    public $body;

    /** @var int */
    public $length;

    /** @var string */
    public $name;

    /** @var SourceLocation */
    public $locationOffset;

    private const LOCATION_CHECKPOINT_INTERVAL = 1024;

    private const MAX_UTF8_BYTES_PER_CHARACTER = 4;

    private const LINE_TERMINATOR_PATTERN = "/\r\n|[\n\r]/";

    private const CHECKPOINT_POSITION            = 0;
    private const CHECKPOINT_LINE                = 1;
    private const CHECKPOINT_LINE_START_POSITION = 2;
    private const CHECKPOINT_BYTE_OFFSET         = 3;

    /** @var string|null */
    private $checkpointedBody;

    /**
     * The body with invalid UTF-8 replaced by question marks, null when the body is valid UTF-8.
     *
     * @var string|null
     */
    private $scrubbedInvalidBody;

    /** @var int */
    private $scannedLength = 0;

    /**
     * Location after every LOCATION_CHECKPOINT_INTERVAL characters, built as far as needed:
     * character position, line, character position where the line starts, byte offset.
     *
     * @var array<int, int[]>
     */
    private $locationCheckpoints = [];

    /**
     * A representation of source input to GraphQL.
     * `name` and `locationOffset` are optional. They are useful for clients who
     * store GraphQL documents in source files; for example, if the GraphQL input
     * starts at line 40 in a file named Foo.graphql, it might be useful for name to
     * be "Foo.graphql" and location to be `{ line: 40, column: 0 }`.
     * line and column in locationOffset are 1-indexed
     *
     * @param string      $body
     * @param string|null $name
     */
    public function __construct($body, $name = null, ?SourceLocation $location = null)
    {
        Utils::invariant(
            is_string($body),
            'GraphQL query body is expected to be string, but got ' . Utils::getVariableType($body)
        );

        $this->body           = $body;
        $this->length         = mb_strlen($body, 'UTF-8');
        $this->name           = $name === '' || $name === null ? 'GraphQL request' : $name;
        $this->locationOffset = $location ?? new SourceLocation(1, 1);

        Utils::invariant(
            $this->locationOffset->line > 0,
            'line in locationOffset is 1-indexed and must be positive'
        );
        Utils::invariant(
            $this->locationOffset->column > 0,
            'column in locationOffset is 1-indexed and must be positive'
        );
    }

    /**
     * @param int $position
     *
     * @return SourceLocation
     */
    public function getLocation($position)
    {
        $this->syncLocationStateWithBody();

        $positionInBody  = max(0, min($position, $this->scannedLength));
        $checkpointIndex = intdiv($positionInBody, self::LOCATION_CHECKPOINT_INTERVAL);
        while (count($this->locationCheckpoints) <= $checkpointIndex) {
            $this->appendLocationCheckpoint();
        }

        $checkpoint = $this->locationCheckpoints[$checkpointIndex];
        $location   = $this->advanceLocation($checkpoint, $positionInBody - $checkpoint[self::CHECKPOINT_POSITION]);

        return new SourceLocation(
            $location[self::CHECKPOINT_LINE],
            $position - $location[self::CHECKPOINT_LINE_START_POSITION] + 1
        );
    }

    /**
     * Returns the text of the given 1-indexed line without its terminator, or null past the last line.
     */
    public function getLine(int $line) : ?string
    {
        if ($line < 1) {
            return null;
        }

        $this->syncLocationStateWithBody();

        $lastCheckpoint = end($this->locationCheckpoints);
        while ($lastCheckpoint[self::CHECKPOINT_LINE] < $line && $lastCheckpoint[self::CHECKPOINT_POSITION] < $this->scannedLength) {
            $this->appendLocationCheckpoint();
            $lastCheckpoint = end($this->locationCheckpoints);
        }

        $low  = 0;
        $high = count($this->locationCheckpoints) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->locationCheckpoints[$middle][self::CHECKPOINT_LINE] < $line) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        $checkpoint  = $this->locationCheckpoints[$low];
        $body        = $this->scannedBody();
        $currentLine = $checkpoint[self::CHECKPOINT_LINE];
        $lineStart   = $checkpoint[self::CHECKPOINT_BYTE_OFFSET];

        while ($currentLine < $line) {
            if (preg_match(self::LINE_TERMINATOR_PATTERN, $body, $match, PREG_OFFSET_CAPTURE, $lineStart) !== 1) {
                return null;
            }

            $lineStart = $match[0][1] + strlen($match[0][0]);
            ++$currentLine;
        }

        $lineEnd = preg_match(self::LINE_TERMINATOR_PATTERN, $body, $match, PREG_OFFSET_CAPTURE, $lineStart) === 1
            ? $match[0][1]
            : strlen($body);

        return substr($body, $lineStart, $lineEnd - $lineStart);
    }

    private function syncLocationStateWithBody() : void
    {
        if ($this->checkpointedBody === $this->body) {
            return;
        }

        $this->checkpointedBody    = $this->body;
        $this->scrubbedInvalidBody = mb_check_encoding($this->body, 'UTF-8')
            ? null
            : $this->scrubWithQuestionMarks($this->body);
        $this->scannedLength       = mb_strlen($this->scannedBody(), 'UTF-8');
        $this->locationCheckpoints = [[0, 1, 0, 0]];
    }

    private function scannedBody() : string
    {
        return $this->scrubbedInvalidBody ?? $this->body;
    }

    private function scrubWithQuestionMarks(string $body) : string
    {
        $substituteCharacter = mb_substitute_character();
        mb_substitute_character(0x3F);
        $scrubbedBody = mb_convert_encoding($body, 'UTF-8', 'UTF-8');
        mb_substitute_character($substituteCharacter);

        return $scrubbedBody;
    }

    private function appendLocationCheckpoint() : void
    {
        $this->locationCheckpoints[] = $this->advanceLocation(end($this->locationCheckpoints), self::LOCATION_CHECKPOINT_INTERVAL);
    }

    /**
     * @param int[] $from
     *
     * @return int[]
     */
    private function advanceLocation(array $from, int $characterCount) : array
    {
        $body                 = $this->scannedBody();
        $byteOffset           = $from[self::CHECKPOINT_BYTE_OFFSET];
        $bytesCoveringSegment = substr($body, $byteOffset, self::MAX_UTF8_BYTES_PER_CHARACTER * $characterCount);
        $segment              = mb_substr($bytesCoveringSegment === false ? '' : $bytesCoveringSegment, 0, $characterCount, 'UTF-8');
        $segmentEnd           = $byteOffset + strlen($segment);

        // A position between CR and LF stays on the line the CR ends.
        $completedSegment = substr($segment, -1) === "\r" && substr($body, $segmentEnd, 1) === "\n"
            ? substr($segment, 0, -1)
            : $segment;
        $line             = $from[self::CHECKPOINT_LINE]
            + substr_count($completedSegment, "\n")
            + substr_count($completedSegment, "\r")
            - substr_count($completedSegment, "\r\n");

        $lineStartPosition = $from[self::CHECKPOINT_LINE_START_POSITION];
        $lastLineLength    = strcspn(strrev($completedSegment), "\r\n");
        if ($lastLineLength < strlen($completedSegment)) {
            $lineStartPosition = $from[self::CHECKPOINT_POSITION]
                + mb_strlen(substr($completedSegment, 0, strlen($completedSegment) - $lastLineLength), 'UTF-8');
        }

        return [$from[self::CHECKPOINT_POSITION] + $characterCount, $line, $lineStartPosition, $segmentEnd];
    }
}
