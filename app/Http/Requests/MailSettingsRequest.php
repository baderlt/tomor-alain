<?php

namespace App\Http\Requests;

use App\Models\NotificationChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class MailSettingsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'smtp_host' => trim((string) $this->input('smtp_host')),
            'smtp_username' => trim((string) $this->input('smtp_username')),
            'smtp_from_address' => trim((string) $this->input('smtp_from_address')),
            'smtp_from_name' => trim((string) $this->input('smtp_from_name')),
        ]);
    }

    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function rules(): array
    {
        return [
            'smtp_enabled' => ['nullable', 'boolean'],
            'smtp_host' => ['nullable', 'string', 'max:253', 'regex:/^(?!-)(?:[A-Za-z0-9-]{1,63}\.)*[A-Za-z0-9][A-Za-z0-9-]{0,62}$/'],
            'smtp_port' => ['nullable', 'integer', 'between:1,65535'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:4096'],
            'smtp_encryption' => ['nullable', Rule::in(['tls', 'ssl', 'none'])],
            'smtp_from_address' => ['nullable', 'email', 'max:255'],
            'smtp_from_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'smtp_host' => __('admin.smtp_host'),
            'smtp_port' => __('admin.smtp_port'),
            'smtp_username' => __('admin.smtp_username'),
            'smtp_password' => __('admin.smtp_password'),
            'smtp_encryption' => __('admin.smtp_encryption'),
            'smtp_from_address' => __('admin.smtp_from_address'),
            'smtp_from_name' => __('admin.smtp_from_name'),
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->boolean('smtp_enabled')) {
                return;
            }

            foreach ([
                'smtp_host',
                'smtp_port',
                'smtp_username',
                'smtp_encryption',
                'smtp_from_address',
                'smtp_from_name',
            ] as $field) {
                if (! filled($this->input($field))) {
                    $validator->errors()->add($field, __('admin.smtp_required_when_enabled'));
                }
            }

            $saved = NotificationChannel::query()
                ->where('code', NotificationChannel::SMTP_MAIL)
                ->first()?->settings ?? [];

            if (! filled($this->input('smtp_password')) && ! filled($saved['password'] ?? null)) {
                $validator->errors()->add('smtp_password', __('admin.smtp_required_when_enabled'));
            }
        }];
    }
}
