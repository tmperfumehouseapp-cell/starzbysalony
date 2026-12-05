<?php
/**
 * Gateways: the payment gateway behind the checkout. ONE small class per gateway, the checkout never knows which.
 *
 * To add another gateway (Razorpay, Cashfree ...): write a class that implements PaymentGateway and add one line to
 * Gateways::all(). Nothing else changes. (Easebuzz is in Services/Easebuzz.php, PhonePe in Services/PhonePe.php.)
 *
 * "test" is a pretend gateway for trying the checkout without money. It is OFF unless you switch it on in
 * Settings > Payments & checkout, and the checkout shows a red "TEST PAYMENTS" bar while it is on.
 */

declare(strict_types=1);

namespace App\Services;

interface PaymentGateway
{
    public function id(): string;

    public function label(): string;

    /**
     * Starts a payment.
     * @param array<string,mixed> $attempt the checkout_attempts row (token, phone ...)
     * @param array<string,mixed> $opts    method (upi|card|netbanking), app (phonepe|gpay|paytm|other)
     * @return array{type:string,url:string,ref:string} type "redirect": send the customer to url
     */
    public function start(array $attempt, int $amountPaise, array $opts): array;
}

final class TestGateway implements PaymentGateway
{
    public function id(): string
    {
        return 'test';
    }

    public function label(): string
    {
        return 'Test mode (no real money)';
    }

    public function start(array $attempt, int $amountPaise, array $opts): array
    {
        return ['type' => 'redirect', 'url' => '/tm-checkout/test-pay?t=' . rawurlencode((string) $attempt['token']), 'ref' => 'TEST-' . strtoupper(bin2hex(random_bytes(4)))];
    }
}

final class Gateways
{
    /** @return array<string,PaymentGateway> */
    public static function all(): array
    {
        return ['test' => new TestGateway(), 'phonepe' => new PhonePe(), 'cashfree' => new Cashfree(), 'easebuzz' => new Easebuzz()];
    }

    /** The gateway chosen in Checkout settings, or null when online payment is not switched on (or the gateway has no key yet). */
    public static function active(): ?PaymentGateway
    {
        // sales team phones (staff link) can use another gateway, e.g. Easebuzz in test mode, while customers keep the real one
        $staff = Orders::get('checkout.staff_gateway', 'none');
        if ($staff !== 'none' && StaffView::isStaff() && ($sg = self::ready($staff)) !== null) {
            return $sg;
        }
        return self::ready(Orders::get('checkout.gateway', 'none'));
    }

    /** The gateway with this id, or null when it is unknown or has no key yet. */
    private static function ready(string $id): ?PaymentGateway
    {
        $g = self::all()[$id] ?? null;
        if (($g instanceof Easebuzz && !Easebuzz::configured()) || ($g instanceof PhonePe && !PhonePe::configured()) || ($g instanceof Cashfree && !Cashfree::configured())) {
            return null;
        }
        return $g;
    }

    /** True when payments through this gateway are not real money (the pretend gateway, or a gateway set to test). */
    public static function testMode(string $id): bool
    {
        return $id === 'test' || ($id === 'easebuzz' && Easebuzz::env() === 'test') || ($id === 'phonepe' && PhonePe::env() === 'test') || ($id === 'cashfree' && Cashfree::env() === 'test');
    }

    /** True while payments are not real: the pretend gateway, or Easebuzz / PhonePe in test mode. The pages then show a red "TEST PAYMENTS" bar. */
    public static function isTest(): bool
    {
        $g = self::active();
        return $g !== null && self::testMode($g->id());
    }

    /** id => label, for the settings screen */
    public static function choices(): array
    {
        $o = ['none' => 'Not switched on yet'];
        foreach (self::all() as $id => $g) {
            $o[$id] = $g->label();
        }
        return $o;
    }
}