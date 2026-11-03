<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;

class Prefixes
{
    private int $code = ApiCodes::OK;
    private string $message = 'Prefix updated!';
    private array $errors = [];
    private ?int $newPrefixId = null;

    public function __construct(Database $db, array $data)
    {
        $type = $this->ReadAction($data);
        if($type === null)
            return;

        if($type === 'create')
        {
            $this->Create($db, $data);
            return;
        }

        $prefixId = $this->ReadPrefixId($data);
        if($prefixId === null)
            return;

        $prefix = $db->Query('SELECT id, prefix_name, prefix_class FROM bit_prefixes WHERE id = ?', $prefixId)->FetchArray();

        if(empty($prefix))
        {
            $this->code = ApiCodes::NOT_FOUND;
            $this->message = Translator::Get('admin.errors.prefix_not_found');
            return;
        }

        // The first two prefixes are built in and must not be changed.
        if((int) $prefix['id'] <= 2)
        {
            $this->code = ApiCodes::FORBIDDEN;
            $this->message = Translator::Get('admin.api.prefix_builtin');
            return;
        }

        if($type === 'delete')
        {
            $this->Delete($db, $prefix);
            return;
        }

        $this->Edit($db, $prefix, $data);
    }

    private function ReadAction(array $data): ?string
    {
        if(!array_key_exists('type', $data) || !is_string($data['type']))
        {
            $this->errors['type'] = Translator::Get('admin.api.prefix_action_string');
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.errors.invalid_prefix_data');
            return null;
        }

        $type = strtolower(trim($data['type']));

        if(!in_array($type, array('create', 'edit', 'delete'), true))
        {
            $this->errors['type'] = Translator::Get('admin.api.prefix_action_invalid');
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.errors.invalid_prefix_data');
            return null;
        }

        return $type;
    }

    private function ReadPrefixId(array $data): ?int
    {
        $prefixId = $data['prefixid'] ?? null;

        if(is_string($prefixId) && ctype_digit($prefixId))
            $prefixId = (int) $prefixId;

        if(!is_int($prefixId) || $prefixId < 1)
        {
            $this->errors['prefixid'] = Translator::Get('admin.api.prefix_id_invalid');
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.errors.invalid_prefix_data');
            return null;
        }

        return $prefixId;
    }

    private function Create(Database $db, array $data): void
    {
        $prefixName = $this->ReadString($data, 'prefixname', Translator::Get('admin.api.labels.prefix_name'));
        $prefixClass = $this->ReadClass($data);

        if(!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.errors.invalid_prefix_data');
            return;
        }

        $duplicate = $db->Query('SELECT id FROM bit_prefixes WHERE prefix_name = ? LIMIT 1', $prefixName)->FetchArray();

        if(!empty($duplicate))
        {
            $this->code = ApiCodes::CONFLICT;
            $this->message = Translator::Get('admin.api.prefix_exists');
            return;
        }

        $db->Query(
            'INSERT INTO bit_prefixes (id,prefix_name,prefix_class,is_removable) VALUES (?,?,?,?)',
            [0, $prefixName, $prefixClass, 1]
        );

        $this->newPrefixId = (int) $db->LastInsertID();
        AuditController::Log(
            $db,
            'prefix.create',
            Translator::Get('audit_log.prefix_created', ['name' => $prefixName, 'class' => $prefixClass]),
            'prefix',
            $this->newPrefixId
        );
        $this->message = Translator::Get('admin.prefixes.created', ['name' => $prefixName]);
    }

    private function Edit(Database $db, array $prefix, array $data): void
    {
        $prefixName = $this->ReadString($data, 'prefixname', Translator::Get('admin.api.labels.prefix_name'));
        $prefixClass = $this->ReadClass($data);

        if(!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.errors.invalid_prefix_data');
            return;
        }

        $db->Query(
            'UPDATE bit_prefixes SET prefix_name = ?, prefix_class = ? WHERE id = ? AND id > 2',
            $prefixName,
            $prefixClass,
            (int) $prefix['id']
        );

        AuditController::Log(
            $db,
            'prefix.update',
            Translator::Get('audit_log.prefix_updated', ['old' => $prefix['prefix_name'], 'new' => $prefixName]),
            'prefix',
            (int) $prefix['id']
        );

        $this->message = Translator::Get('admin.prefixes.updated', ['name' => $prefixName]);
    }

    private function ReadClass(array $data): ?string
    {
        $prefixClass = $this->ReadString($data, 'prefixclass', Translator::Get('admin.api.labels.prefix_class'));

        if($prefixClass !== null && !preg_match('/^[A-Za-z0-9_-]+$/', $prefixClass))
        {
            $this->errors['prefixclass'] = Translator::Get('admin.errors.prefix_class_invalid');
            return null;
        }

        return $prefixClass;
    }

    private function Delete(Database $db, array $prefix): void
    {
        $usage = $db->Query('SELECT COUNT(*) AS total FROM bit_threads WHERE prefix_id = ?', (int) $prefix['id'])->FetchArray();

        if((int) ($usage['total'] ?? 0) > 0)
        {
            $this->code = ApiCodes::CONFLICT;
            $this->message = Translator::Get('admin.errors.prefix_in_use');
            return;
        }

        $db->Query('DELETE FROM bit_prefixes WHERE id = ? AND id > 2', (int) $prefix['id']);

        if($db->AffectedRows() < 1)
        {
            $this->code = ApiCodes::NOT_FOUND;
            $this->message = Translator::Get('admin.errors.prefix_not_found');
            return;
        }

        AuditController::Log(
            $db,
            'prefix.delete',
            Translator::Get('audit_log.prefix_deleted', ['name' => $prefix['prefix_name']]),
            'prefix',
            (int) $prefix['id']
        );

        $this->message = Translator::Get('admin.prefixes.deleted', ['name' => $prefix['prefix_name']]);
    }

    private function ReadString(array $data, string $key, string $label): ?string
    {
        if(!array_key_exists($key, $data) || !is_string($data[$key]))
        {
            $this->errors[$key] = Translator::Get('admin.api.must_be_string', ['label' => $label]);
            return null;
        }

        $value = trim($data[$key]);

        if($value === '')
        {
            $this->errors[$key] = Translator::Get('admin.api.cannot_be_empty', ['label' => $label]);
            return null;
        }

        if(mb_strlen($value) > 64)
        {
            $this->errors[$key] = Translator::Get('admin.api.max_length', ['label' => $label, 'max' => 64]);
            return null;
        }

        return $value;
    }

    public function Response(): void
    {
        $response = ['message' => $this->message];

        if($this->newPrefixId !== null)
            $response['id'] = $this->newPrefixId;

        if(!empty($this->errors))
            $response['errors'] = $this->errors;

        ApiResponse::Generate($this->code, $response);
    }
}

?>
