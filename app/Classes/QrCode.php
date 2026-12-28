<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Small QR code encoder (byte mode, error correction level L, versions 1-20).
 *
 * Codes are drawn on the server so that secrets, such as the two-factor setup
 * key, are never sent to an external image service.
 */
final class QrCode
{
    private const MAX_VERSION = 20;

    /** Error correction bytes per block, by version. */
    private const ECC_LENGTH = [0, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28];

    /** Number of error correction blocks, by version. */
    private const BLOCKS = [0, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8];

    private int $version;
    private int $size;

    /** @var array<int, array<int, bool>> */
    private array $modules;

    /** @var array<int, array<int, bool>> Modules that masks and data must not touch. */
    private array $reserved;

    private function __construct(string $text, ?int $mask)
    {
        $data = $this->EncodeText($text);
        $this->size = $this->version * 4 + 17;
        $this->modules = $this->reserved = array_fill(0, $this->size, array_fill(0, $this->size, false));

        $this->DrawFunctionPatterns();
        $this->DrawData($this->AddErrorCorrection($data));

        if ($mask === null)
        {
            $lowest = PHP_INT_MAX;

            for ($candidate = 0; $candidate < 8; $candidate++)
            {
                $this->ApplyMask($candidate);
                $this->DrawFormat($candidate);
                $penalty = $this->Penalty();
                $this->ApplyMask($candidate);

                if ($penalty < $lowest)
                {
                    $lowest = $penalty;
                    $mask = $candidate;
                }
            }
        }

        $this->ApplyMask($mask);
        $this->DrawFormat($mask);
    }

    /**
     * Encode text as rows of modules, true meaning dark.
     *
     * @param int|null $mask Fixed mask pattern 0-7, or null to pick the best one.
     * @return array<int, array<int, bool>>
     */
    public static function Matrix(string $text, ?int $mask = null): array
    {
        return (new self($text, $mask))->modules;
    }

    /**
     * Render text as an SVG image with the required quiet zone. The colors are
     * fixed because scanners expect dark modules on a light background.
     */
    public static function Svg(string $text, string $label): string
    {
        $matrix = self::Matrix($text);
        $size = count($matrix) + 8;
        $path = '';

        foreach ($matrix as $y => $row)
            foreach ($row as $x => $dark)
                if ($dark)
                    $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" role="img" aria-label="'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '" shape-rendering="crispEdges">'
            . '<path fill="#fff" d="M0 0h' . $size . 'v' . $size . 'H0z"/><path fill="#000" d="' . $path . '"/></svg>';
    }

    /**
     * Pick the smallest version and return the padded data bytes.
     *
     * @return array<int, int>
     */
    private function EncodeText(string $text): array
    {
        $length = strlen($text);

        for ($version = 1; $version <= self::MAX_VERSION; $version++)
        {
            $capacity = intdiv(self::RawBits($version), 8) - self::ECC_LENGTH[$version] * self::BLOCKS[$version];
            $lengthBits = $version < 10 ? 8 : 16;

            if (4 + $lengthBits + $length * 8 <= $capacity * 8)
                break;
        }

        if ($version > self::MAX_VERSION)
            throw new \LengthException('The text is too long for a QR code.');

        $this->version = $version;
        $bits = '0100' . str_pad(decbin($length), $lengthBits, '0', STR_PAD_LEFT);

        for ($i = 0; $i < $length; $i++)
            $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);

        $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));

        for ($pad = 0xEC; count($data) < $capacity; $pad ^= 0xEC ^ 0x11)
            $data[] = $pad;

        return $data;
    }

    /**
     * Modules left for data and error correction in a version.
     */
    private static function RawBits(int $version): int
    {
        $bits = (16 * $version + 128) * $version + 64;

        if ($version >= 2)
        {
            $alignments = intdiv($version, 7) + 2;
            $bits -= (25 * $alignments - 10) * $alignments - 55;

            if ($version >= 7)
                $bits -= 36;
        }

        return $bits;
    }

    /**
     * Split data into blocks, add Reed-Solomon bytes, and interleave them.
     *
     * @param array<int, int> $data
     * @return array<int, int>
     */
    private function AddErrorCorrection(array $data): array
    {
        $blockCount = self::BLOCKS[$this->version];
        $eccLength = self::ECC_LENGTH[$this->version];
        $total = intdiv(self::RawBits($this->version), 8);
        $shortBlocks = $blockCount - $total % $blockCount;
        $shortLength = intdiv($total, $blockCount) - $eccLength;

        // Generator polynomial: the product of (x - 2^i).
        $generator = array_fill(0, $eccLength - 1, 0);
        $generator[] = 1;
        $root = 1;

        for ($i = 0; $i < $eccLength; $i++)
        {
            for ($j = 0; $j < $eccLength; $j++)
                $generator[$j] = self::Multiply($generator[$j], $root) ^ ($generator[$j + 1] ?? 0);

            $root = self::Multiply($root, 2);
        }

        $blocks = $corrections = [];
        $offset = 0;

        for ($i = 0; $i < $blockCount; $i++)
        {
            $length = $shortLength + ($i < $shortBlocks ? 0 : 1);
            $block = array_slice($data, $offset, $length);
            $offset += $length;
            $remainder = array_fill(0, $eccLength, 0);

            foreach ($block as $byte)
            {
                $factor = $byte ^ array_shift($remainder);
                $remainder[] = 0;

                foreach ($generator as $j => $coefficient)
                    $remainder[$j] ^= self::Multiply($coefficient, $factor);
            }

            $blocks[] = $block;
            $corrections[] = $remainder;
        }

        $result = [];

        for ($i = 0; $i <= $shortLength; $i++)
            foreach ($blocks as $block)
                if (isset($block[$i]))
                    $result[] = $block[$i];

        for ($i = 0; $i < $eccLength; $i++)
            foreach ($corrections as $correction)
                $result[] = $correction[$i];

        return $result;
    }

    /**
     * Multiply in GF(2^8) with the QR polynomial 0x11D.
     */
    private static function Multiply(int $a, int $b): int
    {
        $result = 0;

        for ($i = 7; $i >= 0; $i--)
            $result = ($result << 1) ^ (($result >> 7) * 0x11D) ^ (($b >> $i & 1) * $a);

        return $result;
    }

    private function SetFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->reserved[$y][$x] = true;
    }

    private function DrawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++)
        {
            $this->SetFunction(6, $i, $i % 2 === 0);
            $this->SetFunction($i, 6, $i % 2 === 0);
        }

        // Finder patterns with their light separators.
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$centerX, $centerY])
            for ($dy = -4; $dy <= 4; $dy++)
                for ($dx = -4; $dx <= 4; $dx++)
                {
                    $x = $centerX + $dx;
                    $y = $centerY + $dy;
                    $distance = max(abs($dx), abs($dy));

                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size)
                        $this->SetFunction($x, $y, $distance !== 2 && $distance !== 4);
                }

        $positions = $this->AlignmentPositions();
        $last = count($positions) - 1;

        foreach ($positions as $i => $centerX)
            foreach ($positions as $j => $centerY)
            {
                // These corners hold the finder patterns.
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0))
                    continue;

                for ($dy = -2; $dy <= 2; $dy++)
                    for ($dx = -2; $dx <= 2; $dx++)
                        $this->SetFunction($centerX + $dx, $centerY + $dy, max(abs($dx), abs($dy)) !== 1);
            }

        // Reserve the format area; the real bits depend on the mask.
        $this->DrawFormat(0);

        if ($this->version >= 7)
        {
            $remainder = $this->version;

            for ($i = 0; $i < 12; $i++)
                $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);

            $bits = $this->version << 12 | $remainder;

            for ($i = 0; $i < 18; $i++)
            {
                $dark = ($bits >> $i & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->SetFunction($a, $b, $dark);
                $this->SetFunction($b, $a, $dark);
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function AlignmentPositions(): array
    {
        if ($this->version === 1)
            return [];

        $count = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 4 + $count * 2 + 1, $count * 2 - 2) * 2;
        $positions = [];

        for ($i = 0, $position = $this->size - 7; $i < $count - 1; $i++, $position -= $step)
            array_unshift($positions, $position);

        array_unshift($positions, 6);

        return $positions;
    }

    private function DrawFormat(int $mask): void
    {
        // Level L is encoded as 01.
        $data = 1 << 3 | $mask;
        $remainder = $data;

        for ($i = 0; $i < 10; $i++)
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);

        $bits = ($data << 10 | $remainder) ^ 0x5412;
        $bit = static fn(int $i): bool => ($bits >> $i & 1) === 1;

        for ($i = 0; $i <= 5; $i++)
            $this->SetFunction(8, $i, $bit($i));

        $this->SetFunction(8, 7, $bit(6));
        $this->SetFunction(8, 8, $bit(7));
        $this->SetFunction(7, 8, $bit(8));

        for ($i = 9; $i < 15; $i++)
            $this->SetFunction(14 - $i, 8, $bit($i));

        for ($i = 0; $i < 8; $i++)
            $this->SetFunction($this->size - 1 - $i, 8, $bit($i));

        for ($i = 8; $i < 15; $i++)
            $this->SetFunction(8, $this->size - 15 + $i, $bit($i));

        $this->SetFunction(8, $this->size - 8, true);
    }

    /**
     * Place bytes in the zigzag order, two columns at a time from the right.
     *
     * @param array<int, int> $bytes
     */
    private function DrawData(array $bytes): void
    {
        $index = 0;
        $total = count($bytes) * 8;

        for ($right = $this->size - 1; $right >= 1; $right -= 2)
        {
            // The vertical timing pattern is skipped as a whole column.
            if ($right === 6)
                $right = 5;

            $upward = (($right + 1) & 2) === 0;

            for ($step = 0; $step < $this->size; $step++)
                for ($j = 0; $j < 2; $j++)
                {
                    $x = $right - $j;
                    $y = $upward ? $this->size - 1 - $step : $step;

                    if (!$this->reserved[$y][$x] && $index < $total)
                    {
                        $this->modules[$y][$x] = ($bytes[$index >> 3] >> (7 - ($index & 7)) & 1) === 1;
                        $index++;
                    }
                }
        }
    }

    /**
     * Applying the same mask twice restores the original modules.
     */
    private function ApplyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++)
            for ($x = 0; $x < $this->size; $x++)
            {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };

                if ($invert && !$this->reserved[$y][$x])
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
            }
    }

    /**
     * Score how hard the current pattern is to scan; lower is better.
     */
    private function Penalty(): int
    {
        $penalty = 0;
        $dark = 0;
        $rows = [];
        $columns = array_fill(0, $this->size, '');

        foreach ($this->modules as $y => $row)
        {
            $rows[$y] = '';

            foreach ($row as $x => $module)
            {
                $rows[$y] .= $module ? '1' : '0';
                $columns[$x] .= $module ? '1' : '0';
                $dark += $module ? 1 : 0;

                if ($x > 0 && $y > 0 && $module === $row[$x - 1]
                    && $module === $this->modules[$y - 1][$x] && $module === $this->modules[$y - 1][$x - 1])
                    $penalty += 3;
            }
        }

        foreach (array_merge($rows, $columns) as $line)
        {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);

            foreach ($runs[0] as $run)
                $penalty += strlen($run) - 2;

            $penalty += 40 * preg_match_all('/(?=00001011101|10111010000)/', $line);
        }

        return $penalty + 10 * intdiv((int) abs($dark * 20 - $this->size ** 2 * 10), $this->size ** 2);
    }
}
