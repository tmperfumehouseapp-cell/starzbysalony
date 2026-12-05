<?php
/** Settings > Payments & checkout (owner only). */

declare(strict_types=1);

namespace App\Api;

use App\Services\Checkout;
use App\Services\Easebuzz;
use App\Services\Gateways;
use App\Services\PhonePe;
use App\Services\Cashfree;

final class CheckoutApi
{
    public function get(array $in): array
    {
        Checkout::ensure();
        return ['settings' => Checkout::settings(), 'gateways' => Gateways::choices(), 'easebuzz' => $this->easebuzz(), 'phonepe' => $this->phonepe(), 'cashfree' => $this->cashfree()];
    }

    /** Never sends the client secret or webhook password back: only whether they are saved. */
    private function cashfree(): array
    {
        return ['env' => Cashfree::env(), 'app_id' => Cashfree::appId(), 'secret_saved' => Cashfree::secretSaved(), 'webhook' => Cashfree::webhookUrl()];
    }

    /** Creates a Rs. 1 order at Cashfree that nobody pays (no money moves) to prove the App ID, Secret key and mode. */
    public function cashfreeTest(array $in): array
    {
        return Cashfree::selfTest();
    }

    private function phonepe(): array
    {
        return ['env' => PhonePe::env(), 'client_id' => PhonePe::clientId(), 'client_version' => PhonePe::clientVersion(), 'secret_saved' => PhonePe::secretSaved(),
            'hook_user' => PhonePe::webhookUser(), 'hook_pass_saved' => PhonePe::hookPassSaved(), 'webhook' => PhonePe::webhookUrl()];
    }

    /** Logs in to PhonePe and creates a Rs. 1 payment nobody pays (no money moves) to prove the client id, secret and mode. */
    public function phonepeTest(array $in): array
    {
        Checkout::ensure();
        return PhonePe::selfTest();
    }

    /** Never sends the salt back: only whether one is saved. */
    private function easebuzz(): array
    {
        return ['env' => Easebuzz::env(), 'key' => Easebuzz::key(), 'salt_saved' => Easebuzz::saltSaved(), 'webhook' => Easebuzz::webhookUrl()];
    }

    /** Asks Easebuzz for an access key for Rs. 1 (no money moves) to prove the key, salt and mode are right. */
    public function easebuzzTest(array $in): array
    {
        Checkout::ensure();
        return Easebuzz::selfTest();
    }

    public function save(array $in): array
    {
        Checkout::ensure();
        Checkout::saveSettings($in);
        app_log('checkout settings saved');
        return ['settings' => Checkout::settings(), 'gateways' => Gateways::choices(), 'easebuzz' => $this->easebuzz(), 'phonepe' => $this->phonepe(), 'cashfree' => $this->cashfree()];
    }
}