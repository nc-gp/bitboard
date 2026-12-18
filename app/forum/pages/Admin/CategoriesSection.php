<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Request;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\CategoryController;
use Throwable;

class CategoriesSection extends AdminSection
{
    public function Handle(): string
    {
        if (Request::IsPost())
            $this->HandleCategorySubmission();

        return $this->BuildCategories();
    }

    private function HandleCategorySubmission(): void
    {
        if (!$this->CsrfValid())
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = Request::Post('action');
        $categoryID = $this->PostedID('category_id');

        try
        {
            if ($action === 'delete')
            {
                $category = $categoryID > 0 ? CategoryController::GetByID($this->database, $categoryID) : [];

                if (empty($category))
                {
                    $this->AdminError(Translator::Get('admin.errors.category_not_found'));
                    return;
                }

                if (CategoryController::CountForums($this->database, $categoryID) > 0)
                {
                    $this->AdminError(Translator::Get('admin.errors.category_not_empty'));
                    return;
                }

                CategoryController::Delete($this->database, $categoryID);
                AuditController::Log(
                    $this->database,
                    'category.delete',
                    Translator::Get('audit_log.category_deleted', ['name' => $category['category_name']]),
                    'category',
                    $categoryID
                );
                UrlManager::Redirect($this->AdminUrl('categories'));
            }

            if ($action !== 'create' && $action !== 'edit')
            {
                $this->AdminError(Translator::Get('admin.errors.invalid_category_action'));
                return;
            }

            $name = $this->PostedString('category_name');
            $description = $this->PostedString('category_desc');
            $icon = $this->PostedString('category_icon');
            $position = $this->PostedID('category_position');

            if (mb_strlen($name) < 1 || mb_strlen($name) > 128)
            {
                $this->AdminError(Translator::Get('admin.errors.category_name_length'));
                return;
            }

            if (mb_strlen($description) > 256)
            {
                $this->AdminError(Translator::Get('admin.errors.category_desc_length'));
                return;
            }

            if ($icon !== '' && !preg_match('/^[a-z0-9-]{1,64}$/i', $icon))
            {
                $this->AdminError(Translator::Get('admin.errors.icon_category_invalid'));
                return;
            }

            if ($action === 'edit')
            {
                $category = $categoryID > 0 ? CategoryController::GetByID($this->database, $categoryID) : [];

                if (empty($category))
                {
                    $this->AdminError(Translator::Get('admin.errors.category_not_found'));
                    return;
                }

                CategoryController::Update($this->database, $categoryID, $name, $description, $icon, $position);
                AuditController::Log(
                    $this->database,
                    'category.update',
                    Translator::Get('audit_log.category_updated', ['name' => $name]),
                    'category',
                    $categoryID
                );
            }
            else
            {
                CategoryController::Create($this->database, $name, $description, $icon, $position);
                AuditController::Log(
                    $this->database,
                    'category.create',
                    Translator::Get('audit_log.category_created', ['name' => $name]),
                    'category',
                    (int) $this->database->LastInsertID()
                );
            }

            UrlManager::Redirect($this->AdminUrl('categories'));
        }
        catch (Throwable $e)
        {
            error_log('BitBoard category update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_category_failed'));
        }
    }

    private function BuildCategories(): string
    {
        $categories = CategoryController::GetAll($this->database);
        $counts = CategoryController::GetForumCounts($this->database);
        $rows = '';

        foreach ($categories as $category)
        {
            $icon = (string) $category['category_icon'];
            $preview = AdminUi::Icon($icon !== '' ? $icon : 'category');

            $row = new Template('admin/main/categories', 'category');
            $row->AddEscapedEntry('{category_id}', $category['id']);
            $row->AddEscapedEntry('{category_name}', $category['category_name']);
            $row->AddEscapedEntry('{category_desc}', $category['category_desc']);
            $row->AddEscapedEntry('{category_icon}', $category['category_icon']);
            $row->AddEscapedEntry('{category_position}', $category['category_position']);
            $row->AddEscapedEntry('{forum_count}', $counts[(int) $category['id']] ?? 0);
            $row->AddEntry('{icon_preview}', $preview);
            $row->Replace();
            $rows .= $row->template;
        }

        if ($rows === '')
        {
            $empty = new Template('admin/main/categories', 'empty');
            $rows = $empty->template;
        }

        $content = new Template('admin/main', 'categories');
        $content->AddEscapedEntry('{next_position}', CategoryController::NextPosition($this->database));
        $content->AddEntry('{categories}', $rows);
        $content->Replace();

        return $content->template;
    }
}

?>
