<?php

declare(strict_types=1);

use App\Forum\Widgets\PaginationWidget;

require_once dirname(__DIR__) . '/auto_loader.php';

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTPS'] = 'off';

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

function renderPagination(int $currentPage, int $totalItems, int $maximumResults, string $basePath, array $query = []): string
{
    $widget = new PaginationWidget($currentPage, $totalItems, $maximumResults, $basePath, $query);

    return (string) $widget->Template->template;
}

$base = 'http://localhost/forum/1/page/';

// First page: no previous link, next link plus later pages.
$html = renderPagination(1, 25, 10, 'forum/1/page/');
check(str_contains($html, 'class="pagination"'), 'first page: navigation renders');
check(str_contains($html, 'id="currentPage"'), 'first page: current page marker renders');
check(substr_count($html, 'pagination-direction') === 1, 'first page: only the next direction link renders');
check(str_contains($html, 'href="' . $base . '2"'), 'first page: next page link points to page 2');
check(str_contains($html, 'href="' . $base . '3"'), 'first page: final page link points to page 3');
check(!str_contains($html, 'href="' . $base . '1"'), 'first page: current page is not linked');

// Middle page: previous/next links, nearby pages, and trailing gap/total link.
$html = renderPagination(2, 45, 10, 'forum/1/page/');
check(substr_count($html, 'pagination-direction') === 2, 'middle page: previous and next direction links render');
check(str_contains($html, 'href="' . $base . '1"'), 'middle page: previous page link renders');
check(str_contains($html, 'href="' . $base . '3"'), 'middle page: next page link renders');
check(str_contains($html, 'href="' . $base . '4"'), 'middle page: second next page link renders');
check(str_contains($html, 'href="' . $base . '5"'), 'middle page: trailing total page link renders');
check(substr_count($html, 'pagination-gap') === 1, 'middle page: one gap marker renders');
check(preg_match('/id="currentPage"[^>]*>.*?2\s*<\/a>/s', $html) === 1, 'middle page: page 2 is marked current');

// Page 3 of 5: no gaps at either edge.
$html = renderPagination(3, 50, 10, 'forum/1/page/');
check(!str_contains($html, 'pagination-gap'), 'page 3 of 5: no gap markers render');
check(str_contains($html, 'href="' . $base . '2"') && str_contains($html, 'href="' . $base . '4"'), 'page 3 of 5: adjacent page links render');

// Page 4 of 5: leading page 1 link and gap, nearby pages, previous/next links.
$html = renderPagination(4, 50, 10, 'forum/1/page/');
check(substr_count($html, 'pagination-gap') === 1, 'page 4 of 5: one leading gap marker renders');
check(str_contains($html, 'href="' . $base . '1"'), 'page 4 of 5: leading page 1 link renders');
check(str_contains($html, 'href="' . $base . '2"') && str_contains($html, 'href="' . $base . '3"'), 'page 4 of 5: previous page links render');
check(str_contains($html, 'href="' . $base . '5"'), 'page 4 of 5: next page link renders');
check(substr_count($html, 'pagination-direction') === 2, 'page 4 of 5: previous and next direction links render');

// Query parameters are preserved on every generated link.
$query = ['q' => 'php & sql', 'sort' => 'new'];
$html = renderPagination(2, 45, 10, 'search/page/', $query);
$querySuffix = '?q=php+%26+sql&sort=new';
check(str_contains($html, 'href="http://localhost/search/page/1' . $querySuffix . '"'), 'query parameters: previous link keeps filters');
check(str_contains($html, 'href="http://localhost/search/page/3' . $querySuffix . '"'), 'query parameters: next link keeps filters');
check(str_contains($html, 'href="http://localhost/search/page/5' . $querySuffix . '"'), 'query parameters: trailing page link keeps filters');

// Single page: no links and a current page marker only.
$html = renderPagination(1, 5, 10, 'forum/1/page/');
check(str_contains($html, 'id="currentPage"'), 'single page: current page marker renders');
check(!str_contains($html, 'href='), 'single page: no page links render');
check(!str_contains($html, 'pagination-direction'), 'single page: no direction links render');

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All pagination tests passed.' . PHP_EOL;
exit(0);
