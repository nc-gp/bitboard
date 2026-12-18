<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Template;

class PrefixesSection extends AdminSection
{
    public function Handle(): string
    {
        $prefixes = new Template('admin/main/prefixes', 'empty');
        $prefixes = $prefixes->template;
        $data = $this->database->Query('SELECT * FROM bit_prefixes WHERE id > 2')->FetchAll();

        if(!empty($data))
        {
            $prefixes = '';
            $prefix = '';
            foreach ($data as $prefix_data)
            {
                $prefix = new Template('admin/main/prefixes', 'prefix');
                $prefix->AddEscapedEntry('{prefix_name}', $prefix_data['prefix_name']);
                $prefix->AddEscapedEntry('{prefix_class}', $prefix_data['prefix_class']);
                $prefix->AddEscapedEntry('{prefix_id}', $prefix_data['id']);
                $prefix->Replace();
                $prefixes .= $prefix->template;
            }
        }

        $content = new Template('admin/main', 'prefixes');
        $content->AddEntry('{prefixes}', $prefixes);
        $content->Replace();

        return $content->template;
    }
}

?>
