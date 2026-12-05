<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

function median_of_three(float $first, float $second, float $third): float
{
    return max(min($first, $second), min(max($first, $second), $third));
}

/*
 * Median filter with a window of 3: each point becomes the median of
 * (previous, current, next). A single spike disappears completely, while a real
 * temperature change (2+ consecutive readings) is preserved. The first and last
 * points have no neighbour on one side, so they use the median of the 3 edge points
 * (the last point does not wait for the next reading).
 * $points = [[timestamp, temperature], ...] sorted ascending by time.
 */
function median_filter(array $points): array
{
    $count = count($points);
    if ($count < 3) {
        return $points;
    }

    $temperatures = array_column($points, 1);
    $filtered = $points;

    for ($index = 1; $index < $count - 1; $index++) {
        $filtered[$index][1] = median_of_three(
            $temperatures[$index - 1],
            $temperatures[$index],
            $temperatures[$index + 1],
        );
    }

    $filtered[0][1] = median_of_three(
        $temperatures[0],
        $temperatures[1],
        $temperatures[2],
    );
    $lastIndex = $count - 1;
    $filtered[$lastIndex][1] = median_of_three(
        $temperatures[$lastIndex - 2],
        $temperatures[$lastIndex - 1],
        $temperatures[$lastIndex],
    );

    return $filtered;
}
