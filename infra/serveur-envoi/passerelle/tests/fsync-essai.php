<?php

declare(strict_types=1);

namespace Passerelle;

/** Essais seulement : `fsync` du code de la passerelle, qui échoue aux appels numérotés dans $rates (1 = le prochain). */
final class FsyncEssai
{
    /** @var list<int> */
    public static array $rates = [];
}

/** @param resource $flux */
function fsync($flux): bool
{
    $rate = in_array(1, FsyncEssai::$rates, true);
    FsyncEssai::$rates = array_values(array_filter(array_map(static fn (int $n): int => $n - 1, FsyncEssai::$rates)));

    return ! $rate && \fsync($flux);
}
