<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\AvatarUtils;
use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\RankController;

class DashboardSection extends AdminSection
{
    public function Handle(): string
    {
        return $this->BuildDashboard();
    }

    private function BuildQuickLink(string $url, string $icon, string $label): string
    {
        $template = new Template('admin/main/home', 'quick_link');
        $template->AddEscapedEntry('{url}', $url);
        $template->AddEscapedEntry('{icon}', $icon);
        $template->AddEscapedEntry('{label}', $label);
        $template->Replace();

        return $template->template;
    }

    private function BuildStatCard(string $label, string $value, string $icon, string $url = ''): string
    {
        $body = new Template('admin/main/home', 'stat_body');
        $body->AddEscapedEntry('{icon}', $icon);
        $body->AddEscapedEntry('{value}', $value);
        $body->AddEscapedEntry('{label}', $label);
        $body->Replace();

        $template = new Template('admin/main/home', $url !== '' ? 'stat_link' : 'stat');
        $template->AddEntry('{body}', $body->template);

        if ($url !== '')
            $template->AddEscapedEntry('{url}', $url);

        $template->Replace();

        return $template->template;
    }

    private function BuildPeriodLinks(int $activeDays): string
    {
        $links = '';

        foreach ([7, 14, 30] as $days)
        {
            $template = new Template('admin/main/home', 'period_link');
            $template->AddEscapedEntry('{url}', $this->AdminUrl('?days=' . $days));
            $template->AddEscapedEntry('{label}', Translator::Get('admin.home.period_' . $days));
            $template->AddEntry('{active_class}', $days === $activeDays ? ' is-active' : '');
            $template->Replace();
            $links .= $template->template;
        }

        return $links;
    }

    private function BuildTrend(int $current, int $previous): array
    {
        if ($previous === 0)
        {
            return $current > 0
                ? ['class' => 'is-up', 'label' => Translator::Get('admin.home.trend_new')]
                : ['class' => 'is-flat', 'label' => Translator::Get('admin.home.trend_none')];
        }

        $change = (int) round((($current - $previous) / $previous) * 100);

        if ($change > 0)
            return ['class' => 'is-up', 'label' => Translator::Get('admin.home.trend_up', ['percent' => $change])];

        if ($change < 0)
            return ['class' => 'is-down', 'label' => Translator::Get('admin.home.trend_down', ['percent' => $change])];

        return ['class' => 'is-flat', 'label' => Translator::Get('admin.home.trend_flat')];
    }

    private function GetDailyCounts(string $table, string $column, int $days = 14, bool $excludeSystem = false): array
    {
        $start = Timezone::StorageDateTime('today')->modify('-' . ($days - 1) . ' days');
        $counts = [];

        for ($i = 0; $i < $days; $i++)
        {
            $date = $start->modify('+' . $i . ' days')->format('Y-m-d');
            $counts[$date] = 0;
        }

        $sql = 'SELECT DATE(' . $column . ') AS day, COUNT(*) AS total
            FROM ' . $table . '
            WHERE ' . $column . ' >= ?'
            . ($excludeSystem ? ' AND is_system = 0' : '')
            . ' GROUP BY DATE(' . $column . ')';

        $rows = $this->database->Query($sql, $start->format('Y-m-d H:i:s'))->FetchAll();

        foreach ($rows as $row)
        {
            $day = (string) $row['day'];

            if (array_key_exists($day, $counts))
                $counts[$day] = (int) $row['total'];
        }

        return $counts;
    }

    private function GetPeriodTotal(
        string $table,
        string $column,
        int $start,
        int $end,
        bool $excludeSystem = false
    ): int
    {
        $sql = 'SELECT COUNT(*) AS total
            FROM ' . $table . '
            WHERE ' . $column . ' >= ? AND ' . $column . ' < ?'
            . ($excludeSystem ? ' AND is_system = 0' : '');

        $row = $this->database->Query(
            $sql,
            Timezone::StorageTimestamp($start),
            Timezone::StorageTimestamp($end)
        )->FetchArray();

        return (int) ($row['total'] ?? 0);
    }

    private function BuildActivityChart(string $title, string $icon, string $modifier, array $values, array $labels, array $trend): string
    {
        $maximum = count($values) > 0 ? max(1, max($values)) : 1;
        $total = array_sum($values);
        $bars = '';
        $count = count($values);
        $slot = $count > 0 ? 280 / $count : 0;
        $barWidth = max(4, (int) floor($slot * 0.6));
        $index = 0;

        foreach ($values as $value)
        {
            if ($value > 0)
            {
                $height = max(2, (int) round(($value / $maximum) * 64));
                $x = (int) round($index * $slot + ($slot - $barWidth) / 2);
                $y = 76 - $height;

                $bar = new Template('admin/main/home', 'chart_bar');
                $bar->AddEscapedEntry('{x}', $x);
                $bar->AddEscapedEntry('{y}', $y);
                $bar->AddEscapedEntry('{width}', $barWidth);
                $bar->AddEscapedEntry('{height}', $height);
                $bar->AddEscapedEntry('{modifier}', $modifier);
                $bar->AddEscapedEntry('{tooltip}', ($labels[$index] ?? '') . ': ' . $value);
                $bar->Replace();
                $bars .= $bar->template;
            }

            $index++;
        }

        $template = new Template('admin/main/home', 'chart');
        $template->AddEscapedEntry('{icon}', $icon);
        $template->AddEscapedEntry('{title}', $title);
        $template->AddEscapedEntry('{total}', number_format($total));
        $template->AddEscapedEntry('{aria_label}', Translator::Get('admin.home.chart_aria', ['title' => $title]));
        $template->AddEscapedEntry('{trend_class}', $trend['class'] ?? 'is-flat');
        $template->AddEscapedEntry('{trend_label}', $trend['label'] ?? '');
        $template->AddEntry('{bars}', $bars);
        $template->AddEntry('{chart_message}', $total === 0
            ? '<text x="140" y="42" text-anchor="middle" class="admin-chart-empty-text">'
                . htmlspecialchars(Translator::Get('admin.home.no_activity'), ENT_QUOTES, 'UTF-8') . '</text>'
            : '');
        $template->AddEscapedEntry('{first_label}', $labels[0] ?? '');
        $template->AddEscapedEntry('{last_label}', $labels[$count - 1] ?? '');
        $template->Replace();

        return $template->template;
    }

    private function BuildRecentThreads(): string
    {
        $rows = $this->database->Query('SELECT t.id, t.thread_title, t.thread_timestamp,
                f.forum_name, a.id AS author_id, a.username, r.rank_format
            FROM bit_threads AS t
            JOIN bit_forums AS f ON f.id = t.forum_id
            JOIN bit_accounts AS a ON a.id = t.user_id
            JOIN bit_ranks AS r ON r.id = a.rank_id
            ORDER BY t.thread_timestamp DESC, t.id DESC
            LIMIT 5')->FetchAll();

        if (empty($rows))
            return (new Template('admin/main/home', 'threads_empty'))->template;

        $html = '';

        foreach ($rows as $row)
        {
            $template = new Template('admin/main/home', 'thread');
            $template->AddEscapedEntry('{thread_title}', $row['thread_title']);
            $template->AddEntry('{thread_url}', UrlManager::ThreadUrl(
                (int) $row['id'],
                Slug::FromTitle($row['thread_title'])
            ));
            $template->AddEscapedEntry('{forum_name}', $row['forum_name']);
            $template->AddEntry('{author}', UsernameUtils::Format($row['rank_format'], $row['username']));
            $template->AddEscapedEntry('{author_url}', $this->serverPath . 'profile/' . (int) $row['author_id']);
            $template->AddEscapedEntry('{time}', RelativeTime::Convert($row['thread_timestamp']));
            $template->Replace();
            $html .= $template->template;
        }

        return $html;
    }

    private function BuildRecentMembers(): string
    {
        $rows = $this->database->Query('SELECT a.id, a.username, a.avatar, a.reg_date,
                r.rank_name, r.rank_format
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.is_system = 0
            ORDER BY a.reg_date DESC, a.id DESC
            LIMIT 5')->FetchAll();

        if (empty($rows))
            return (new Template('admin/main/home', 'members_empty'))->template;

        $html = '';

        foreach ($rows as $row)
        {
            $template = new Template('admin/main/home', 'member');
            $template->AddEntry('{avatar}', AvatarUtils::GetPath($row['avatar']));
            $template->AddEntry('{username}', UsernameUtils::Format($row['rank_format'], $row['username']));
            $template->AddEscapedEntry('{profile_url}', $this->serverPath . 'profile/' . (int) $row['id']);
            $template->AddEscapedEntry('{rank_name}', $row['rank_name']);
            $template->AddEscapedEntry('{joined}', RelativeTime::Convert($row['reg_date']));
            $template->Replace();
            $html .= $template->template;
        }

        return $html;
    }

    private function BuildDashboard(): string
    {
        $stats = $this->database->Query('SELECT
                (SELECT COUNT(*) FROM bit_accounts WHERE is_system = 0) AS members,
                (SELECT COUNT(*) FROM bit_threads) AS threads,
                (SELECT COUNT(*) FROM bit_posts) AS posts,
                (SELECT COUNT(*) FROM bit_forums) AS forums,
                (SELECT COUNT(*) FROM bit_reports WHERE status = \'open\') AS open_reports,
                (SELECT COUNT(*) FROM bit_pending_posts) AS pending_posts')->FetchArray();

        $online = AccountController::CountOnline($this->database);
        $canManageUsers = SessionManager::HasPermission(Permissions::MANAGING_USERS);
        $canManageRanks = SessionManager::HasPermission(Permissions::MANAGING_ROLES);
        $canViewReports = SessionManager::HasPermission(Permissions::VIEWING_REPORTS);

        $cards = '';
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_members'), number_format((int) ($stats['members'] ?? 0)), 'users', $this->serverPath . 'members/page/1');
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_threads'), number_format((int) ($stats['threads'] ?? 0)), 'messages', $this->serverPath);
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_posts'), number_format((int) ($stats['posts'] ?? 0)), 'message-2', $this->serverPath);
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_forums'), number_format((int) ($stats['forums'] ?? 0)), 'layout-grid', $this->AdminUrl('forums'));

        if ($canViewReports)
            $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_open_reports'), number_format((int) ($stats['open_reports'] ?? 0)), 'flag', $this->serverPath . 'reports/page/1');

        if ($canViewReports && (int) ($stats['pending_posts'] ?? 0) > 0)
            $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_pending'), number_format((int) $stats['pending_posts']), 'hourglass', $this->serverPath . 'pending/page/1');

        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_online'), number_format($online), 'user-check', $this->serverPath . 'online');

        $days = Request::Input('days');
        $days = in_array($days, ['7', '14', '30'], true) ? (int) $days : 14;

        $threadCounts = $this->GetDailyCounts('bit_threads', 'thread_timestamp', $days);
        $postCounts = $this->GetDailyCounts('bit_posts', 'post_timestamp', $days);
        $memberCounts = $this->GetDailyCounts('bit_accounts', 'reg_date', $days, true);

        $labels = [];
        foreach (array_keys($threadCounts) as $date)
            $labels[] = RelativeTime::MonthDay($date);

        $currentStart = Timezone::StorageDateTime('today')->modify('-' . ($days - 1) . ' days')->getTimestamp();
        $previousStart = Timezone::StorageDateTime('today')->modify('-' . (($days - 1) + $days) . ' days')->getTimestamp();

        $threadPrevious = $this->GetPeriodTotal('bit_threads', 'thread_timestamp', $previousStart, $currentStart);
        $postPrevious = $this->GetPeriodTotal('bit_posts', 'post_timestamp', $previousStart, $currentStart);
        $memberPrevious = $this->GetPeriodTotal('bit_accounts', 'reg_date', $previousStart, $currentStart, true);

        $charts = $this->BuildActivityChart(Translator::Get('admin.home.chart_threads'), 'messages', 'is-threads', $threadCounts, $labels, $this->BuildTrend(array_sum($threadCounts), $threadPrevious))
            . $this->BuildActivityChart(Translator::Get('admin.home.chart_posts'), 'message-2', 'is-posts', $postCounts, $labels, $this->BuildTrend(array_sum($postCounts), $postPrevious))
            . $this->BuildActivityChart(Translator::Get('admin.home.chart_members'), 'user-plus', 'is-members', $memberCounts, $labels, $this->BuildTrend(array_sum($memberCounts), $memberPrevious));

        $usersLink = $canManageUsers
            ? $this->BuildQuickLink($this->AdminUrl('users'), 'users', Translator::Get('admin.nav.users'))
            : '';
        $bansLink = $canManageUsers
            ? $this->BuildQuickLink($this->AdminUrl('bans'), 'gavel', Translator::Get('admin.nav.bans'))
            : '';
        $ranksLink = $canManageRanks
            ? $this->BuildQuickLink($this->AdminUrl('ranks'), 'shield', Translator::Get('admin.nav.ranks'))
            : '';

        $content = new Template('admin/main', 'home');
        $content->AddEscapedEntry('{username}', SessionManager::UserValue('username', ''));
        $content->AddEscapedEntry('{rankname}', RankController::GetRankNameByID($this->database, (int) SessionManager::UserValue('rank_id', 0)));
        $content->AddEntry('{stats}', $cards);
        $content->AddEntry('{charts}', $charts);
        $content->AddEscapedEntry('{days}', $days);
        $content->AddEntry('{period_links}', $this->BuildPeriodLinks($days));
        $content->AddEntry('{recent_threads}', $this->BuildRecentThreads());
        $content->AddEntry('{recent_members}', $this->BuildRecentMembers());
        $content->AddEntry('{users_link}', $usersLink);
        $content->AddEntry('{bans_link}', $bansLink);
        $content->AddEntry('{ranks_link}', $ranksLink);
        $content->Replace();

        return $content->template;
    }
}

?>
