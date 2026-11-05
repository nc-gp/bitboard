<?php

declare(strict_types=1);

namespace App\Forum\Widgets;

use App\Classes\Template;
use App\Classes\UrlManager;

/**
 * The PaginationWidget class generates a pagination widget with dynamic page links.
 */
class PaginationWidget
{
    public $Template;
    private int $currentPage;
    private int $totalItems;
    private int $maximumResults;
    private string $baseRedirectPath;
    private string $queryString = '';

    /**
     * Constructor to initialize the PaginationWidget with necessary parameters.
     *
     * @param int    $currentPage      The current page number.
     * @param int    $totalItems       The total number of items to paginate.
     * @param int    $maximumResults   The maximum results per page.
     * @param string $baseRedirectPath The base path for page redirects.
     * @param array  $queryParameters  Optional query parameters to preserve.
     */
    public function __construct(int $currentPage, int $totalItems, int $maximumResults, string $baseRedirectPath, array $queryParameters = [])
    {
        $this->currentPage = $currentPage;
        $this->totalItems = $totalItems;
        $this->maximumResults = $maximumResults;
        $this->baseRedirectPath = $baseRedirectPath;
        $this->queryString = count($queryParameters) > 0 ? '?' . http_build_query($queryParameters) : '';
        $this->Template = new Template('pagination', 'pagination');
        $this->Do();
    }

    /**
     * Create a pagination link template with the current route prefix.
     */
    private function CreatePageTemplate(string $name): Template
    {
        $template = new Template('pagination', $name);
        $template->AddEntry('{pagination_url}', UrlManager::GetPath() . $this->baseRedirectPath);
        $template->AddEntry('{pagination_query}', $this->queryString);

        return $template;
    }

    /**
     * Generate the pagination widget with dynamic page links.
     */
    private function Do()
    {
        $totalPages = (int) ceil($this->totalItems / $this->maximumResults);

        // Check if there are pages to display.
        if ($totalPages <= 0)
            return;

        $btnprev = '';

        if ($this->currentPage > 1)
        {
            $btnprevTemplate = $this->CreatePageTemplate('prev_button');
            $btnprevTemplate->AddEntry('{page}', $this->currentPage - 1);
            $btnprevTemplate->Replace();
            $btnprev = $btnprevTemplate->template;
        }

        $startdots = '';

        if ($this->currentPage > 3)
        {
            $startdocsTemplate = $this->CreatePageTemplate('start_dots');
            $startdocsTemplate->Replace();
            $startdots = $startdocsTemplate->template;
        }

        $pagesub1 = '';
        $pagesub2 = '';

        if ($this->currentPage - 2 > 0)
        {
            $pagesub2Template = $this->CreatePageTemplate('page_m2');
            $pagesub2Template->AddEntry('{page}', $this->currentPage - 2);
            $pagesub2Template->Replace();
            $pagesub2 = $pagesub2Template->template;
        }

        if ($this->currentPage - 1 > 0)
        {
            $pagesub1Template = $this->CreatePageTemplate('page_m1');
            $pagesub1Template->AddEntry('{page}', $this->currentPage - 1);
            $pagesub1Template->Replace();
            $pagesub1 = $pagesub1Template->template;
        }

        $currentPageTemplate = new Template('pagination', 'page_current');
        $currentPageTemplate->AddEntry('{page}', $this->currentPage);
        $currentPageTemplate->Replace();

        $pageadd1 = '';
        $pageadd2 = '';

        if ($this->currentPage + 1 <= $totalPages)
        {
            $pageadd1Template = $this->CreatePageTemplate('page_next');
            $pageadd1Template->AddEntry('{page}', $this->currentPage + 1);
            $pageadd1Template->Replace();
            $pageadd1 = $pageadd1Template->template;
        }

        if ($this->currentPage + 2 <= $totalPages)
        {
            $pageadd2Template = $this->CreatePageTemplate('page_next');
            $pageadd2Template->AddEntry('{page}', $this->currentPage + 2);
            $pageadd2Template->Replace();
            $pageadd2 = $pageadd2Template->template;
        }

        $enddots = '';

        if ($this->currentPage < $totalPages - 2)
        {
            $enddocsTemplate = $this->CreatePageTemplate('end_dots');
            $enddocsTemplate->AddEntry('{page}', $totalPages);
            $enddocsTemplate->Replace();
            $enddots = $enddocsTemplate->template;
        }

        $btnnext = '';

        if ($this->currentPage < $totalPages)
        {
            $btnnextTemplate = $this->CreatePageTemplate('next_button');
            $btnnextTemplate->AddEntry('{page}', $this->currentPage + 1);
            $btnnextTemplate->Replace();
            $btnnext = $btnnextTemplate->template;
        }

        $this->Template->AddEntry('{prev_button}', $btnprev);
        $this->Template->AddEntry('{start_dots}', $startdots);
        $this->Template->AddEntry('{page_prev_m2}', $pagesub2);
        $this->Template->AddEntry('{page_prev_m1}', $pagesub1);
        $this->Template->AddEntry('{current_page}', $currentPageTemplate->template);
        $this->Template->AddEntry('{page_next_m1}', $pageadd1);
        $this->Template->AddEntry('{page_next_m2}', $pageadd2);
        $this->Template->AddEntry('{end_dots}', $enddots);
        $this->Template->AddEntry('{next_button}', $btnnext);
        $this->Template->Replace();
    }
}

?>
