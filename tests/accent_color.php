<?php

declare(strict_types=1);

use App\Classes\AccentColor;

require_once dirname(__DIR__) . '/auto_loader.php';

$failed = 0;

function check(bool $condition, string $message): void
{
    global $failed;

    if ($condition)
    {
        echo 'ok - ' . $message . PHP_EOL;
        return;
    }

    $failed++;
    fwrite(STDERR, 'FAIL - ' . $message . PHP_EOL);
}


function rgb(string $hex): array
{
    return array_map('hexdec', str_split(substr($hex, 1), 2));
}

check(AccentColor::Normalize(' #FACC15 ') === '#facc15', 'normalize: case and spaces');
foreach (['', 'red', '#fff', '#12345g', "#123456\n;", '#1234567', 'url(#123456)'] as $value)
    check(AccentColor::Normalize($value) === '', 'normalize: rejects ' . json_encode($value));

check(AccentColor::StyleTag((object) ['forum_accent' => '']) === '', 'style: nothing without a custom color');
check(AccentColor::StyleTag((object) ['forum_accent' => '</style>']) === '', 'style: nothing for a damaged setting');
$style = AccentColor::StyleTag((object) ['forum_accent' => '#1d4ed8']);
check(substr_count($style, '--primary:') === 3 && substr_count($style, '</style>') === 1, 'style: covers light, automatic dark, and dark');

// Every color, from black to white, has to give readable text in both schemes.
$worst = ['button' => 21.0, 'hover' => 21.0, 'text' => 21.0, 'visible' => 21.0, 'tint' => 21.0];
$sameHover = 0;
$levels = ['00', '1a', '33', '4d', '66', '80', '99', 'b3', 'cc', 'e6', 'ff'];
foreach ($levels as $r) foreach ($levels as $g) foreach ($levels as $b) foreach ([false, true] as $dark)
{
    $all = AccentColor::Shades('#' . $r . $g . $b, $dark);
    $shades = array_map(static fn (string $value): array => $value[0] === '#' ? rgb($value) : [], $all);
    preg_match('/^rgba\((\d+), (\d+), (\d+), ([\d.]+)\)$/', $all['--primary-focus'], $rgba);
    $page = $dark ? 0 : 255;
    $tint = array_map(static fn (string $channel): float => $page + ((int) $channel - $page) * (float) $rgba[4], array_slice($rgba, 1, 3));
    $worst['tint'] = min($worst['tint'], AccentColor::Contrast($tint, $dark ? [187, 198, 206] : [65, 84, 98]));
    $worst['button'] = min($worst['button'], AccentColor::Contrast($shades['--primary'], $shades['--primary-inverse']));
    $worst['hover'] = min($worst['hover'], AccentColor::Contrast($shades['--primary-hover'], $shades['--primary-inverse']));
    $worst['text'] = min($worst['text'], AccentColor::Contrast($shades['--primary-text'], $dark ? [26, 26, 26] : [230, 230, 230]));
    $worst['visible'] = min($worst['visible'], AccentColor::Contrast($shades['--primary'], $dark ? [26, 26, 26] : [255, 255, 255]));
    $sameHover += $shades['--primary-hover'] === $shades['--primary'] ? 1 : 0;
}
check($worst['button'] >= 4.5, 'contrast: text on buttons, worst ' . round($worst['button'], 2));
check($worst['hover'] >= 4.5, 'contrast: text on hovered buttons, worst ' . round($worst['hover'], 2));
check($worst['text'] >= 4.5, 'contrast: links and accent text, worst ' . round($worst['text'], 2));
check($worst['visible'] >= 1.3, 'contrast: buttons stand out from the page, worst ' . round($worst['visible'], 2));
check($worst['tint'] >= 4.45, 'contrast: ordinary text on tinted backgrounds, worst ' . round($worst['tint'], 2));
check($sameHover === 0, 'hover: always differs from the resting color');

if ($failed > 0)
    exit(1);

echo PHP_EOL . 'All accent color tests passed.' . PHP_EOL;
exit(0);
