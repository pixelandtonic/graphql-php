<?php

declare(strict_types=1);

namespace GraphQL\Utils;

use function strcmp;

/**
 * A way to keep track of pairs of things when the ordering of the pair does
 * not matter. Each pair is stored once, keyed by its lexically smaller member.
 */
class PairSet
{
    /** @var bool[][] */
    private $data;

    public function __construct()
    {
        $this->data = [];
    }

    /**
     * @param string $a
     * @param string $b
     * @param bool   $areMutuallyExclusive
     *
     * @return bool
     */
    public function has($a, $b, $areMutuallyExclusive)
    {
        $result = strcmp($a, $b) < 0
            ? $this->data[$a][$b] ?? null
            : $this->data[$b][$a] ?? null;
        if ($result === null) {
            return false;
        }
        // areMutuallyExclusive being false is a superset of being true,
        // hence if we want to know if this PairSet "has" these two with no
        // exclusivity, we have to ensure it was added as such.
        if ($areMutuallyExclusive === false) {
            return $result === false;
        }

        return true;
    }

    /**
     * @param string $a
     * @param string $b
     * @param bool   $areMutuallyExclusive
     */
    public function add($a, $b, $areMutuallyExclusive)
    {
        // Each pair is stored once, under its lexically smaller member.
        if (strcmp($a, $b) < 0) {
            $this->data[$a][$b] = $areMutuallyExclusive;
        } else {
            $this->data[$b][$a] = $areMutuallyExclusive;
        }
    }
}
