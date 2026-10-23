<?php

namespace App\Http\Requests;

use App\Models\NotificationChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class NotificationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    public function rules(): array
    {
        return [
            'twilio_whatsapp_enabled' => ['nullable', 'boolean'],
            'twilio_account_sid' => ['nullable', 'string', 'regex:/^AC[a-fA-F0-9]{32}$/'],
            'twilio_auth_token' => ['nullable', 'string', 'min:16', 'max:255'],
            'twilio_whatsapp_from' => ['nullable', 'string', 'regex:/^(?:whatsapp:)?\+[1-9][0-9]{7,14}$/'],
            'twilio_admin_whatsapp_to' => ['nullable', 'string', 'regex:/^(?:whatsapp:)?\+[1-9][0-9]{7,14}$/'],
            'twilio_content_sid' => ['nullable', 'string', 'regex:/^HX[a-fA-F0-9]{32}$/'],
            'twilio_failed_content_sid' => ['nullable', 'string', 'regex:/^HX[a-fA-F0-9]{32}$/'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->boolean('twilio_whatsapp_enabled')) {
                return;
            }

            $saved = NotificationChannel::query()
                ->where('code', NotificationChannel::TWILIO_WHATSAPP)
                ->first()?->settings ?? [];

            foreach ([
                'twilio_account_sid' => 'account_sid',
                'twilio_auth_token' => 'auth_token',
                'twilio_whatsapp_from' => 'from',
                'twilio_admin_whatsapp_to' => 'to',
            ] as $field => $setting) {
                if (! filled($this->input($field)) && ! filled($saved[$setting] ?? null)) {
                    $validator->errors()->add($field, __('admin.twilio_required_when_enabled'));
                }
            }
        }];
    }
}
