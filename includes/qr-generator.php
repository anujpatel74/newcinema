<?php
/**
 * CINEMA BOOKING - Pure-PHP Local QR Code SVG Generator (Zero External Dependencies)
 *
 * Implements ISO/IEC 18004 QR Code Version 1..10 (Byte mode, Error Correction Level M)
 * with GF(256) Reed-Solomon error correction and 8-mask penalty scoring.
 * Renders crisp offline-safe `data:image/svg+xml;base64,...` URIs without needing
 * external HTTP APIs (api.qrserver.com) or PHP GD/Imagick extensions.
 */

if (!function_exists('qr_gf_init')) {
    function qr_gf_tables(): array {
        static $tables = null;
        if ($tables !== null) {
            return $tables;
        }
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        $tables = ['exp' => $exp, 'log' => $log];
        return $tables;
    }

    function qr_gf_mul(int $a, int $b): int {
        if ($a === 0 || $b === 0) return 0;
        $t = qr_gf_tables();
        return $t['exp'][$t['log'][$a] + $t['log'][$b]];
    }

    function qr_rs_generator_poly(int $degree): array {
        $poly = [1];
        $t = qr_gf_tables();
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($poly) + 1, 0);
            $factor = $t['exp'][$i];
            foreach ($poly as $idx => $coef) {
                $next[$idx] ^= $coef;
                $next[$idx + 1] ^= qr_gf_mul($coef, $factor);
            }
            $poly = $next;
        }
        return $poly;
    }

    function qr_rs_encode(array $data, int $ecCount): array {
        $gen = qr_rs_generator_poly($ecCount);
        $buf = array_merge($data, array_fill(0, $ecCount, 0));
        $dataLen = count($data);
        for ($i = 0; $i < $dataLen; $i++) {
            $lead = $buf[$i];
            if ($lead !== 0) {
                for ($j = 0; $j < count($gen); $j++) {
                    $buf[$i + $j] ^= qr_gf_mul($gen[$j], $lead);
                }
            }
        }
        return array_slice($buf, $dataLen);
    }

    /**
     * Level M parameters for Versions 1..10:
     * [maxBytesCapacity, totalCodewords, ecPerBlock, [[groupBlocks, dataPerBlock], ...], alignmentPositions]
     */
    function qr_version_specs(): array {
        return [
            1  => [14,  26,  10, [[1, 16]], []],
            2  => [26,  44,  16, [[1, 28]], [6, 18]],
            3  => [42,  70,  26, [[1, 44]], [6, 22]],
            4  => [62,  100, 18, [[2, 32]], [6, 26]],
            5  => [84,  134, 24, [[2, 43]], [6, 30]],
            6  => [106, 172, 16, [[4, 27]], [6, 34]],
            7  => [122, 196, 18, [[4, 31]], [6, 22, 38]],
            8  => [152, 242, 22, [[2, 38], [2, 39]], [6, 24, 42]],
            9  => [180, 292, 22, [[3, 36], [2, 37]], [6, 26, 46]],
            10 => [213, 346, 26, [[4, 43], [1, 44]], [6, 28, 50]],
        ];
    }

    function qr_build_codewords(string $payload, int $version, array $spec): array {
        [$maxBytes, $totalCw, $ecPerBlock, $blockGroups] = $spec;
        $totalDataCw = 0;
        foreach ($blockGroups as [$cnt, $dcw]) {
            $totalDataCw += $cnt * $dcw;
        }

        // Bit stream: Byte mode indicator (0100) + 8/16-bit length + UTF-8 bytes
        $bytes = array_values(unpack('C*', $payload));
        $len = count($bytes);
        $bits = [0, 1, 0, 0]; // Byte mode
        $charCountBits = $version <= 9 ? 8 : 16;
        for ($i = $charCountBits - 1; $i >= 0; $i--) {
            $bits[] = ($len >> $i) & 1;
        }
        foreach ($bytes as $b) {
            for ($i = 7; $i >= 0; $i--) {
                $bits[] = ($b >> $i) & 1;
            }
        }

        $maxDataBits = $totalDataCw * 8;
        $termLen = min(4, $maxDataBits - count($bits));
        for ($i = 0; $i < $termLen; $i++) {
            $bits[] = 0;
        }
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $codewords = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $val = 0;
            for ($j = 0; $j < 8; $j++) {
                $val = ($val << 1) | ($bits[$i + $j] ?? 0);
            }
            $codewords[] = $val;
        }

        $padBytes = [0xEC, 0x11];
        $padIdx = 0;
        while (count($codewords) < $totalDataCw) {
            $codewords[] = $padBytes[$padIdx % 2];
            $padIdx++;
        }

        // Split into RS blocks & interleave
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        $maxDataBlockLen = 0;
        foreach ($blockGroups as [$cnt, $dcw]) {
            for ($k = 0; $k < $cnt; $k++) {
                $blk = array_slice($codewords, $offset, $dcw);
                $offset += $dcw;
                $dataBlocks[] = $blk;
                $ecBlocks[] = qr_rs_encode($blk, $ecPerBlock);
                if ($dcw > $maxDataBlockLen) {
                    $maxDataBlockLen = $dcw;
                }
            }
        }

        $final = [];
        for ($col = 0; $col < $maxDataBlockLen; $col++) {
            foreach ($dataBlocks as $blk) {
                if (isset($blk[$col])) {
                    $final[] = $blk[$col];
                }
            }
        }
        for ($col = 0; $col < $ecPerBlock; $col++) {
            foreach ($ecBlocks as $blk) {
                if (isset($blk[$col])) {
                    $final[] = $blk[$col];
                }
            }
        }

        // Convert to bit stream + remainder bits
        $outBits = [];
        foreach ($final as $cw) {
            for ($b = 7; $b >= 0; $b--) {
                $outBits[] = ($cw >> $b) & 1;
            }
        }
        $remainderBits = [1 => 0, 2 => 7, 3 => 7, 4 => 7, 5 => 7, 6 => 7, 7 => 0, 8 => 0, 9 => 0, 10 => 0];
        for ($r = 0; $r < ($remainderBits[$version] ?? 0); $r++) {
            $outBits[] = 0;
        }

        return $outBits;
    }

    function qr_place_finder(array &$grid, array &$reserved, int $size, int $r0, int $c0): void {
        for ($dr = -1; $dr <= 7; $dr++) {
            for ($dc = -1; $dc <= 7; $dc++) {
                $r = $r0 + $dr;
                $c = $c0 + $dc;
                if ($r < 0 || $r >= $size || $c < 0 || $c >= $size) continue;
                $isDark = (
                    $dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6 &&
                    ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6 || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4))
                );
                $grid[$r][$c] = $isDark ? 1 : 0;
                $reserved[$r][$c] = true;
            }
        }
    }

    function qr_place_alignment(array &$grid, array &$reserved, int $rc, int $cc): void {
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $r = $rc + $dr;
                $c = $cc + $dc;
                if ($reserved[$r][$c]) continue;
                $isDark = (max(abs($dr), abs($dc)) === 2 || ($dr === 0 && $dc === 0));
                $grid[$r][$c] = $isDark ? 1 : 0;
                $reserved[$r][$c] = true;
            }
        }
    }

    function qr_format_bits(int $maskId): int {
        // Error correction Level M = 00 -> data = (00 << 3) | maskId
        $data = ($maskId & 0x07);
        $bits = $data << 10;
        $gen = 0x537;
        for ($i = 4; $i >= 0; $i--) {
            if ($bits & (1 << ($i + 10))) {
                $bits ^= ($gen << $i);
            }
        }
        $raw = (($data << 10) | $bits) ^ 0x5412;
        return $raw;
    }

    function qr_version_bits(int $version): int {
        $bits = $version << 12;
        $gen = 0x1F25;
        for ($i = 5; $i >= 0; $i--) {
            if ($bits & (1 << ($i + 12))) {
                $bits ^= ($gen << $i);
            }
        }
        return ($version << 12) | $bits;
    }

    function qr_apply_format_info(array &$grid, int $size, int $maskId): void {
        $fmt = qr_format_bits($maskId);
        for ($i = 0; $i < 15; $i++) {
            $bit = ($fmt >> $i) & 1;
            // First copy around top-left finder
            if ($i < 6) {
                $grid[8][$i] = $bit;
            } elseif ($i < 8) {
                $grid[8][$i + 1] = $bit;
            } elseif ($i === 8) {
                $grid[7][8] = $bit;
            } else {
                $grid[14 - $i][8] = $bit;
            }
            // Second copy: bits 0..7 along top-right, bits 8..14 along bottom-left (leaving dark module at $size-8 untouched)
            if ($i < 8) {
                $grid[8][$size - 1 - $i] = $bit;
            } else {
                $grid[$size - 15 + $i][8] = $bit;
            }
        }
    }

    function qr_penalty_score(array $grid, int $size): int {
        $penalty = 0;
        // Rule 1 & Rule 3 horizontal & vertical
        for ($r = 0; $r < $size; $r++) {
            $runH = 1; $runV = 1;
            for ($c = 1; $c < $size; $c++) {
                if ($grid[$r][$c] === $grid[$r][$c - 1]) $runH++;
                else {
                    if ($runH >= 5) $penalty += 3 + ($runH - 5);
                    $runH = 1;
                }
                if ($grid[$c][$r] === $grid[$c - 1][$r]) $runV++;
                else {
                    if ($runV >= 5) $penalty += 3 + ($runV - 5);
                    $runV = 1;
                }
            }
            if ($runH >= 5) $penalty += 3 + ($runH - 5);
            if ($runV >= 5) $penalty += 3 + ($runV - 5);
        }
        // Rule 2: 2x2 blocks
        for ($r = 0; $r < $size - 1; $r++) {
            for ($c = 0; $c < $size - 1; $c++) {
                $sum = $grid[$r][$c] + $grid[$r + 1][$c] + $grid[$r][$c + 1] + $grid[$r + 1][$c + 1];
                if ($sum === 0 || $sum === 4) $penalty += 3;
            }
        }
        // Rule 4: dark ratio
        $dark = 0;
        for ($r = 0; $r < $size; $r++) {
            $dark += array_sum($grid[$r]);
        }
        $pct = ($dark * 100) / ($size * $size);
        $penalty += (int)(abs($pct - 50) / 5) * 10;
        return $penalty;
    }

    function qr_build_matrix(string $payload): ?array {
        $byteLen = strlen($payload);
        $specs = qr_version_specs();
        $chosenVersion = null;
        $chosenSpec = null;
        foreach ($specs as $v => $sp) {
            if ($byteLen <= $sp[0]) {
                $chosenVersion = $v;
                $chosenSpec = $sp;
                break;
            }
        }
        if ($chosenVersion === null) {
            return null;
        }

        $size = 21 + 4 * ($chosenVersion - 1);
        $grid = array_fill(0, $size, array_fill(0, $size, 0));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        qr_place_finder($grid, $reserved, $size, 0, 0);
        qr_place_finder($grid, $reserved, $size, 0, $size - 7);
        qr_place_finder($grid, $reserved, $size, $size - 7, 0);

        // Alignment patterns
        $align = $chosenSpec[4];
        if (!empty($align)) {
            foreach ($align as $ar) {
                foreach ($align as $ac) {
                    if ($reserved[$ar][$ac]) continue;
                    qr_place_alignment($grid, $reserved, $ar, $ac);
                }
            }
        }

        // Timing patterns
        for ($i = 8; $i < $size - 8; $i++) {
            $bit = ($i % 2 === 0) ? 1 : 0;
            if (!$reserved[6][$i]) {
                $grid[6][$i] = $bit;
                $reserved[6][$i] = true;
            }
            if (!$reserved[$i][6]) {
                $grid[$i][6] = $bit;
                $reserved[$i][6] = true;
            }
        }

        // Dark module
        $grid[4 * $chosenVersion + 9][8] = 1;
        $reserved[4 * $chosenVersion + 9][8] = true;

        // Reserve format info zones
        for ($i = 0; $i < 9; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $reserved[8][$size - 1 - $i] = true;
            $reserved[$size - 1 - $i][8] = true;
        }

        // Reserve & write version info zones for Version >= 7
        if ($chosenVersion >= 7) {
            $vBits = qr_version_bits($chosenVersion);
            for ($i = 0; $i < 18; $i++) {
                $b = ($vBits >> $i) & 1;
                $r = intdiv($i, 3);
                $c = $size - 11 + ($i % 3);
                $grid[$r][$c] = $b;
                $reserved[$r][$c] = true;
                $grid[$c][$r] = $b;
                $reserved[$c][$r] = true;
            }
        }

        $dataBits = qr_build_codewords($payload, $chosenVersion, $chosenSpec);

        // Place data modules in right-to-left 2-column zig-zag
        $bitIdx = 0;
        $up = true;
        for ($col = $size - 1; $col > 0; $col -= 2) {
            if ($col === 6) $col--; // Skip timing column
            for ($step = 0; $step < $size; $step++) {
                $r = $up ? ($size - 1 - $step) : $step;
                for ($offset = 0; $offset < 2; $offset++) {
                    $c = $col - $offset;
                    if (!$reserved[$r][$c]) {
                        $grid[$r][$c] = $dataBits[$bitIdx] ?? 0;
                        $bitIdx++;
                    }
                }
            }
            $up = !$up;
        }

        // Evaluate all 8 masks and keep lowest penalty
        $bestGrid = $grid;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $cand = $grid;
            for ($r = 0; $r < $size; $r++) {
                for ($c = 0; $c < $size; $c++) {
                    if ($reserved[$r][$c]) continue;
                    $invert = match ($mask) {
                        0 => (($r + $c) % 2) === 0,
                        1 => ($r % 2) === 0,
                        2 => ($c % 3) === 0,
                        3 => (($r + $c) % 3) === 0,
                        4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0,
                        5 => (($r * $c) % 2 + ($r * $c) % 3) === 0,
                        6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                        7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0,
                    };
                    if ($invert) {
                        $cand[$r][$c] ^= 1;
                    }
                }
            }
            qr_apply_format_info($cand, $size, $mask);
            $score = qr_penalty_score($cand, $size);
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestGrid = $cand;
            }
        }

        return ['size' => $size, 'matrix' => $bestGrid];
    }

    /**
     * Generates an offline-ready SVG QR Code data URI for any UPI URI or ticket link.
     * Falls back gracefully to a local vector pass badge if text exceeds Version 10 capacity.
     */
    function generate_qr_data_uri(string $data, int $pixelSize = 180): string {
        $qr = qr_build_matrix($data);
        if ($qr === null) {
            // Graceful deterministic fallback badge SVG if payload exceeds Version 10
            $safeHash = strtoupper(substr(hash('sha256', $data), 0, 12));
            $fallbackSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $pixelSize . '" height="' . $pixelSize . '" viewBox="0 0 180 180">'
                . '<rect width="180" height="180" rx="10" fill="#ffffff"/>'
                . '<rect x="10" y="10" width="160" height="160" rx="6" fill="none" stroke="#111111" stroke-width="3"/>'
                . '<text x="90" y="82" text-anchor="middle" font-family="monospace" font-size="14" font-weight="bold" fill="#111111">CINEMA PASS</text>'
                . '<text x="90" y="108" text-anchor="middle" font-family="monospace" font-size="12" fill="#555555">' . htmlspecialchars($safeHash, ENT_QUOTES, 'UTF-8') . '</text>'
                . '</svg>';
            return 'data:image/svg+xml;base64,' . base64_encode($fallbackSvg);
        }

        $n = $qr['size'];
        $quiet = 4;
        $dim = $n + $quiet * 2;
        $paths = [];
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($qr['matrix'][$r][$c] === 1) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $paths[] = "M{$x} {$y}h1v1h-1z";
                }
            }
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $pixelSize . '" height="' . $pixelSize . '" viewBox="0 0 ' . $dim . ' ' . $dim . '" shape-rendering="crispEdges">'
            . '<rect width="' . $dim . '" height="' . $dim . '" fill="#ffffff"/>'
            . '<path fill="#090B10" d="' . implode('', $paths) . '"/>'
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
