<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Request;

class MetaCustomerData
{
    public function fromRequest(Request $request, ?Order $order = null): array
    {
        $data = array_filter([
            'client_ip_address' => filter_var($request->ip(), FILTER_VALIDATE_IP) ?: null,
            'client_user_agent' => mb_substr((string) $request->userAgent(), 0, 1024),
            'fbp' => $this->cookie($request->cookie('_fbp')),
            'fbc' => $this->cookie($request->cookie('_fbc')),
        ]);

        if (! isset($data['fbc'])) {
            $click = $request->query('fbclid');
            if (is_string($click) && preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $click)) {
                $data['fbc'] = 'fb.1.'.now()->getTimestampMs().'.'.$click;
            } elseif ($request->hasSession()) {
                $data['fbc'] = $this->cookie($request->session()->get('meta.fbc'));
            }
        }
        if ($request->hasSession() && ! empty($data['fbc'])) {
            $request->session()->put('meta.fbc', $data['fbc']);
        }
        $data = array_filter($data);

        if ($order) {
            $email = mb_strtolower(trim((string) $order->email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $data['em'] = [hash('sha256', $email)];
            }
            // The owner confirmed UAE local telephone numbers. This does not infer
            // nationality, residence, or a country matching field from currency.
            $phone = trim((string) $order->phone);
            $digits = preg_replace('/\D/', '', $phone);
            if (str_starts_with($phone, '+') || str_starts_with($phone, '00')) {
                $digits = str_starts_with($phone, '00') ? substr($digits, 2) : $digits;
            } elseif (preg_match('/^0?([2-4679][0-9]{7}|5[0-9]{8})$/D', $digits)) {
                $digits = '971'.ltrim($digits, '0');
            } elseif (! preg_match('/^971[0-9]{8,9}$/D', $digits)) {
                $digits = '';
            }
            if (preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) {
                $data['ph'] = [hash('sha256', $digits)];
            }
            $city = trim((string) $order->city);
            $placeholders = array_map(fn ($locale) => trans('store.map_city', [], $locale), ['ar', 'en', 'fr']);
            if ($city !== '' && ! in_array($city, $placeholders, true)) {
                $city = preg_replace('/[^\p{L}]/u', '', mb_strtolower($city));
                if ($city !== '') {
                    $data['ct'] = [hash('sha256', $city)];
                }
            }
            // Checkout uses synthetic names. No customer account exists here.
        }

        return $data;
    }

    private function cookie(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^fb\.[0-9]+\.[0-9]{13}\.[A-Za-z0-9_-]{1,200}$/D', $value)
            ? $value : null;
    }
}
