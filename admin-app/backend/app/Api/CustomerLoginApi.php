<?php
/** Settings > Customer login: switch "My account" on, choose the SMS company for the OTP, send a test. Owner only. */

declare(strict_types=1);

namespace App\Api;

use App\Services\CustomerAuth;
use App\Services\Orders;
use App\Services\Sms;

final class CustomerLoginApi
{
    public function get(array $in): array
    {
        CustomerAuth::ensure();
        return ['enabled' => CustomerAuth::enabled(), 'sms' => Sms::settings(), 'stats' => CustomerAuth::stats(), 'ready' => Sms::ready()];
    }

    /** Params: enabled, provider, key (empty = keep), template */
    public function save(array $in): array
    {
        Sms::save($in);
        $on = filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($on && !Sms::ready()) {
            throw new ApiException('Saved the SMS settings, but login stays off: choose the SMS company and paste its key first.', 422);
        }
        Orders::set('accounts.enabled', $on ? '1' : '0');
        return $this->get([]);
    }

    /** Params: phone. Sends a real OTP SMS (code 123456 is never used: a random one, only to check delivery). */
    public function test(array $in): array
    {
        $phone = CustomerAuth::phone((string) ($in['phone'] ?? ''));
        try {
            Sms::sendOtp($phone, (string) random_int(100000, 999999));
        } catch (ApiException $e) {
            // the owner sees what the SMS company really said (low balance, route not active, wrong key ...)
            throw new ApiException(Sms::$lastError !== '' ? 'Not sent. The SMS company said: ' . Sms::$lastError : $e->getMessage(), 422);
        }
        return ['sent' => true];
    }
}
