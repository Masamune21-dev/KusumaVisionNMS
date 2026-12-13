<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOltSystemNameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->canEditOltConnection($this->route('olt'));
    }

    public function rules(): array
    {
        return [
            'sys_name' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?\z/'],
        ];
    }

    public function attributes(): array
    {
        return ['sys_name' => 'sysName'];
    }
}
