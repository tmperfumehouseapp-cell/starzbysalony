<?php
/**
 * PayFront: the page a customer opens from a payment link.
 *
 *   GET  /pay/TOKEN          the order, the delivery address (can be corrected) and the Pay button. One HTML answer, styles and script inline
 *                            (no extra files to load, so it opens fast on a phone).
 *   POST /tm-pay/start       checks the address, starts the payment with the gateway (same gateway as the checkout)
 *
 * Everything about money is worked out in Services/PayLinks.php; this file only draws the page and passes data in and out.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Services\Orders;
use App\Services\PayLinks;

final class PayFront
{
    private const BRAND = 'TM Perfume House';
    private const STATES = ['Andaman and Nicobar Islands', 'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chandigarh', 'Chhattisgarh', 'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jammu and Kashmir', 'Jharkhand', 'Karnataka', 'Kerala', 'Ladakh', 'Lakshadweep', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Puducherry', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal'];

    public static function handle(string $method, string $path): bool
    {
        if (!str_starts_with($path, '/pay/') && !str_starts_with($path, '/tm-pay/')) {
            return false;
        }
        try {
            if ($method === 'GET' && $path === '/pay/r') {
                self::back();
            } elseif ($method === 'GET' && str_starts_with($path, '/pay/')) {
                self::page(substr($path, 5));
            } elseif ($method === 'POST' && $path === '/tm-pay/start') {
                self::guardPost();
                $in = self::body();
                self::json(PayLinks::start((string) ($in['t'] ?? ''), $in));
            } else {
                self::json(['error' => 'Not found'], 404);
            }
        } catch (\Throwable $e) {
            app_log('paylink error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            if ($method === 'POST') {
                self::json(['ok' => false, 'error' => 'Something went wrong. Please try again.'], 500);
            }
            self::shell('Something went wrong', '<div class="msg"><h1>Something went wrong</h1><p>Please try again in a minute, or WhatsApp us.</p></div>', 500);
        }
        return true;
    }

    // ------------------------------------------------------------------ page

    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The Meta Purchase data of a link paid in the last 6 hours (not for test payments); '' otherwise. */
    private static function purchaseJs(array $v): string
    {
        if ($v['test_mode'] || $v['paid_age'] === null || $v['paid_age'] > 21600) {
            return '';
        }
        $o = ['number' => $v['number'], 'total' => $v['total'], 'items' => array_map(static fn($i) => ['variant_id' => $i['variant_id'], 'qty' => $i['qty'], 'price' => $i['price']], $v['items'])];
        return 'window.TMPX_PURCHASE=' . json_encode($o, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . ';';
    }

    private static function rs(float $v): string
    {
        return str_replace('Rs. ', '₹', Orders::inr($v));
    }

    private static function page(string $token): never
    {
        // link previews made by WhatsApp / Facebook and search robots are not the customer: do not count them as a visit
        $bot = (bool) preg_match('/bot|crawl|spider|preview|facebookexternalhit|whatsapp|slurp/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $v = PayLinks::view($token, !$bot);
        if ($v === null) {
            self::shell('Link not found', '<div class="msg"><div class="em">🔗</div><h1>This link is not valid</h1><p>Please check the link, or WhatsApp us and we will send a new one.</p></div>', 404);
        }
        $wa = $v['support_wa'] !== '' ? '<p class="wap"><a class="wa" href="https://wa.me/' . self::e($v['support_wa']) . '?text=' . rawurlencode('Hello, about my order ' . $v['number']) . '">Chat with us on WhatsApp</a></p>' : '';

        if ($v['state'] === 'paid') {
            $more = $v['attempt_token'] !== '' ? '<p><a class="btn" href="/checkout/thank-you?t=' . self::e($v['attempt_token']) . '">See your order details</a></p>' : '';
            self::shell('Payment received', '<div class="msg ok"><div class="tick"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#0E8A4A" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div><h1>Payment received 🎉</h1><p>Thank you! Your order <b>' . self::e($v['number']) . '</b> is confirmed.</p>' . ($v['later'] > 0 ? '<p>Balance ' . self::rs($v['later']) . ' to pay on delivery.</p>' : '') . $more . $wa . '</div>', 200, $v['test_mode'], self::purchaseJs($v));
        }
        if ($v['state'] === 'cancelled') {
            self::shell('Link cancelled', '<div class="msg"><div class="em">🚫</div><h1>This link was cancelled</h1><p>Please ask us for a new one.</p>' . $wa . '</div>', 200, $v['test_mode']);
        }
        if ($v['state'] === 'expired') {
            self::shell('Link expired', '<div class="msg"><div class="em">⏳</div><h1>This link has expired</h1><p>Your order <b>' . self::e($v['number']) . '</b> is saved. Ask us to open the link again.</p>' . $wa . '</div>', 200, $v['test_mode']);
        }

        // the complimentary perfume: ticked when the page opens, so the amounts below already include it
        $g = is_array($v['gift'] ?? null) && !empty($v['gift']['picks']) ? $v['gift'] : null;
        $gp = $g ? $g['picks'][0] : null;
        $gAdd = $gp ? (int) $gp['charge'] / 100 : 0.0;

        // ---- items
        $rows = '';
        foreach ($v['items'] as $i) {
            $img = $i['thumb'] ? '<img src="' . self::e($i['thumb']) . '" alt="" width="56" height="56" loading="lazy" decoding="async">' : '<span class="ph"></span>';
            $rows .= '<div class="it">' . $img . '<div class="in"><b>' . self::e($i['title']) . '</b>' . ($i['variant'] !== '' && $i['variant'] !== 'Default Title' ? '<small>' . self::e($i['variant']) . '</small>' : '') . '<small>Qty ' . (int) $i['qty'] . '</small></div><div class="pr">' . self::rs((float) $i['amount']) . '</div></div>';
        }
        if ($gp) {          // the gifts as lines of the order (the first is in when the page opens), each with its own Remove; the page script redraws them
            $rows .= '<div id="g-rows">' . self::giftLine($gp, (int) $g['ml'], 0) . '</div>';
        }
        $tot = '<div class="r"><span>Subtotal</span><span id="st">' . self::rs($v['subtotal'] + $gAdd) . '</span></div>';      // the gift is a line of the order above, so it is in the subtotal
        if ($v['discount'] > 0) {
            $tot .= '<div class="r g"><span>Discount</span><span>- ' . self::rs($v['discount']) . '</span></div>';
        }
        $tot .= '<div class="r"><span>Shipping</span><span>' . ($v['shipping'] > 0 ? self::rs($v['shipping']) : 'Free') . '</span></div>';
        if ($v['cod_fee'] > 0) {
            $tot .= '<div class="r"><span>Cash on delivery fee</span><span>' . self::rs($v['cod_fee']) . '</span></div>';
        }
        $tot .= '<div class="r t"><span>Order total</span><span id="ot">' . self::rs($v['total'] + $gAdd) . '</span></div>';

        $payBox = $v['later'] > 0 ? '<div class="pay"><div><span>Pay now</span><b id="pn">' . self::rs($v['pay_now'] + $gAdd) . '</b></div><div class="bal"><span>Balance on delivery</span><b>' . self::rs($v['later']) . '</b></div></div>' : '';
        $first = trim(explode(' ', trim((string) $v['name']))[0] ?? '');
        $hero = '<div class="hero"><span class="hi">' . ($first !== '' ? 'Hi ' . self::e(ucfirst($first)) . ' 👋' : 'Hello 👋') . '</span><h1>Complete your payment</h1><p>Order <b>' . self::e($v['number']) . '</b> · ' . count($v['items']) . (count($v['items']) === 1 ? ' item' : ' items') . '</p>'
            . '<div class="amt"><small>Amount to pay</small><b id="amt">' . self::rs($v['pay_now'] + $gAdd) . '</b></div>'
            . '<div class="steps"><span class="on"><i>1</i>Check address</span><span><i>2</i>Pay securely</span><span><i>3</i>Done</span></div></div>';

        $A = $v['address'];
        $opts = '<option value="">Choose state</option>';
        $states = self::STATES;
        if ($A['state'] !== '' && !in_array($A['state'], $states, true)) {
            $states[] = $A['state'];
        }
        foreach ($states as $s) {
            $opts .= '<option' . ($s === $A['state'] ? ' selected' : '') . '>' . self::e($s) . '</option>';
        }
        $off = !$v['gateway_on'] ? '<div class="warn">Online payment is not switched on yet. Please WhatsApp us to pay.</div>' : '';
        $failed = isset($_GET['failed']) ? '<div class="fail">The payment did not go through. No money was taken. You can try again.</div>' : '';

        $form = '<form id="f" novalidate autocomplete="on"><input type="text" name="website" id="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">'
            . '<div class="fld"><label for="a-name">Full name</label><input id="a-name" name="name" autocomplete="name" value="' . self::e($v['name']) . '"><em></em></div>'
            . '<div class="fld"><label>Mobile</label><div class="ro">' . self::e($v['phone']) . '</div></div>'
            . '<div class="fld"><label for="a-line1">Address</label><input id="a-line1" name="line1" autocomplete="address-line1" placeholder="House no., building, street, area" value="' . self::e($A['line1']) . '"><em></em></div>'
            . '<div class="fld"><label for="a-line2">Landmark <small>(optional)</small></label><input id="a-line2" name="line2" autocomplete="address-line2" value="' . self::e($A['line2']) . '"><em></em></div>'
            . '<div class="two"><div class="fld"><label for="a-pincode">Pincode</label><input id="a-pincode" name="pincode" inputmode="numeric" maxlength="6" autocomplete="postal-code" value="' . self::e($A['pincode']) . '"><em></em></div>'
            . '<div class="fld"><label for="a-city">City</label><input id="a-city" name="city" autocomplete="address-level2" value="' . self::e($A['city']) . '"><em></em></div></div>'
            . '<div class="fld"><label for="a-state">State</label><select id="a-state" name="state" autocomplete="address-level1">' . $opts . '</select><em></em></div>'
            . '<div class="fld"><label for="a-email">Email <small>(optional, for your receipt)</small></label><input id="a-email" name="email" type="email" inputmode="email" autocomplete="email" value="' . self::e($v['email']) . '"><em></em></div>'
            . '<div class="err" id="err" role="alert"></div>'
            . '<button class="btn pri" id="go" type="submit"' . ($v['gateway_on'] ? '' : ' disabled') . '><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg><span id="gol">Pay ' . self::rs($v['pay_now'] + $gAdd) . ' securely</span><svg class="ar" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>'
            . '<div class="logos" aria-label="UPI, cards, net banking"><span>UPI</span><span>GPay</span><span>PhonePe</span><span>Paytm</span><span>Cards</span><span>NetBanking</span></div>'
            . '<p class="fine">🔒 You pay on the next secure screen. We never see your card details.</p></form>';

        $body = $failed . $off . $hero
            . '<div class="card"><h2><i class="ic">🛍️</i>Your order <span>' . self::e($v['number']) . '</span></h2>' . $rows . '<div class="tot">' . $tot . '</div>' . $payBox . '</div>'
            . ($g ? self::giftCard($g, $first, (string) $v['expires']) : '')
            . '<div class="card"><h2><i class="ic">📍</i>Delivery address</h2><p class="sub">Please check it and correct anything that is wrong.</p>' . $form . '</div>'
            . '<div class="trust"><span><i>🛡️</i>100% secure</span><span><i>🚚</i>Free shipping</span><span><i>🔁</i>Easy exchange</span></div>'
            . '<p class="fine c">⏰ This link works till ' . self::e($v['expires']) . '.</p>' . $wa;

        $js = self::js($token, $g ? [
            'pay' => $v['pay_now'], 'total' => $v['total'], 'sub' => $v['subtotal'], 'ml' => (int) $g['ml'], 'max' => (int) ($g['max'] ?? 1), 'who' => $first !== '' ? ucfirst($first) : '',
            'picks' => array_map(static fn($p) => ['v' => $p['variant_id'], 'add' => (int) $p['charge'] / 100, 'mrp' => (int) $p['mrp'] / 100, 'n' => $p['title'], 'b' => $p['because'], 't' => (string) ($p['thumb'] ?? '')], $g['picks']),
        ] : null);
        if (!$v['test_mode']) {     // Meta AddPaymentInfo when Pay is pressed (pixel.js sends it once); test links send nothing, like the Purchase
            $js = 'window.TMPX_PAYINFO=' . json_encode(['method' => $v['later'] > 0 ? 'cod' : 'online', 'total' => (float) $v['total'],
                'lines' => array_map(static fn($i) => ['variant_id' => $i['variant_id'], 'qty' => $i['qty'], 'unit' => $i['price']], $v['items'])], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . ';' . $js;
        }
        self::shell('Pay for order ' . $v['number'], $body, 200, $v['test_mode'], $js);
    }

    /** One gift line in "Your order": picture, what it is worth, and Remove. */
    private static function giftLine(array $p, int $ml, int $k): string
    {
        $img = $p['thumb'] ? '<img src="' . self::e($p['thumb']) . '" alt="" width="56" height="56" loading="lazy" decoding="async">' : '<span class="ph"></span>';
        return '<div class="it grow">' . $img . '<div class="in">' . self::giftRow($p, $ml) . '<button type="button" class="gx" data-rm="' . $k . '">✕ Remove gift</button></div></div>';
    }

    /** The inside of the gift line in "Your order" (the page script draws the same again when the customer changes the pick). */
    private static function giftRow(array $p, int $ml): string
    {
        $mrp = (int) $p['mrp'] / 100;
        $add = (int) $p['charge'] / 100;
        $save = $mrp - $add;
        $off = $mrp > $add ? (int) round($save * 100 / $mrp) : 0;
        $ml = max(1, $ml);
        return '<div class="ghead"><b>🎁 ' . self::e($p['title']) . '</b><span class="gpr2">' . ($save > 0 ? '<s>' . self::rs($mrp) . '</s>' : '') . '<b>' . self::rs($add) . '</b></span></div>'
            . '<small>' . $ml . ' ml · Complimentary gift' . ($off > 0 ? ' <span class="gtag">' . $off . '% OFF</span>' : '') . '</small>'
            . ($save > 0 ? '<div class="gnote">Normally <s>' . self::rs($mrp) . '</s>, yours for just <b>' . self::rs($add) . '</b> <span class="gsave">You save ' . self::rs($save) . '</span></div>' : '')
            . '<ul class="gticks"><li>💛 Picked for you because you love <b>' . self::e($p['because']) . '</b></li>'
            . '<li>✓ Full ' . $ml . ' ml bottle, same quality as your order</li>'
            . ($save > 0 ? '<li>✓ Only ₹' . (int) round($add / $ml) . '/ml <s>normally ₹' . (int) round($mrp / $ml) . '/ml</s></li>' : '')
            . '<li>✓ Same parcel · no extra delivery charge</li></ul>';
    }

    /** "Riya, you chose X, so we picked Y just for you" (the name is left out when we do not know it). */
    private static function giftMsg(string $first, string $because, string $title): string
    {
        return ($first !== '' ? self::e(ucfirst($first)) . ', you' : 'You') . ' chose <b>' . self::e($because) . '</b>, so we picked <b>' . self::e($title) . '</b> just for you: a perfume with the same vibe, at a special thank-you price 💛';
    }

    /**
     * The complimentary perfume card: three small tiles side by side (the first is chosen), the value (% off, price per ml),
     * same parcel / deadline / exchange, and Remove (asks once) / Add back.
     */
    private static function giftCard(array $g, string $first, string $expires): string
    {
        $p0 = $g['picks'][0];
        $ml = max(1, (int) $g['ml']);
        $tiles = '';
        foreach ($g['picks'] as $k => $p) {
            $img = $p['thumb'] ? '<img src="' . self::e($p['thumb']) . '" alt="" width="96" height="120" loading="lazy" decoding="async">' : '<span class="ph"></span>';
            $mrp = (int) $p['mrp'] / 100;
            $add = (int) $p['charge'] / 100;
            $off = $mrp > $add ? (int) round(($mrp - $add) * 100 / $mrp) : 0;
            $tiles .= '<button type="button" class="gp' . ($k === 0 ? ' sel' : '') . '" data-i="' . $k . '" aria-pressed="' . ($k === 0 ? 'true' : 'false') . '" aria-label="' . self::e($p['title']) . ($k === 0 ? ', added' : ', tap to add') . '">'
                . '<span class="gim">' . $img . ($off > 0 ? '<em class="goff">' . $off . '% OFF</em>' : '') . '<i class="gk" aria-hidden="true"></i></span>'
                . '<b class="gn">' . self::e($p['title']) . '</b>'
                . '<span class="gpr">' . ($mrp > $add ? '<s>' . self::rs($mrp) . '</s>' : '') . '<b>' . self::rs($add) . '</b></span><span class="gadd">' . ($k === 0 ? '✓ Added' : '+ Add') . '</span></button>';
        }
        $mrp0 = (int) $p0['mrp'] / 100;
        $add0 = (int) $p0['charge'] / 100;
        $save = $mrp0 - $add0;
        $perMl = '<span id="g-ml">Just <b>₹' . (int) round($add0 / $ml) . '/ml</b>' . ($mrp0 > $add0 ? ' <s>normally ₹' . (int) round($mrp0 / $ml) . '/ml</s>' : '') . '</span>';
        return '<div class="card gift" id="gift"><span class="gbow" aria-hidden="true">🎀</span><div class="grib">🎁 Complimentary · ' . $ml . ' ml</div>'
            . '<h2>A little gift, just for you</h2>'
            . '<div id="g-on"><p class="sub" id="g-msg">' . self::giftMsg($first, (string) $p0['because'], (string) $p0['title']) . '</p>'
            . '<div class="gsl"><div class="gl" id="g-list">' . $tiles . '</div></div>'
            . (count($g['picks']) > 3 ? '<div class="gdots" id="g-dots" aria-hidden="true">' . str_repeat('<i></i>', (int) ceil(count($g['picks']) / 3)) . '</div><p class="gswipe">👉 Swipe to see all ' . count($g['picks']) . ' perfumes</p>' : '')
            . '<div class="gval"><span id="g-sv"' . ($save > 0 ? '' : ' hidden') . '>You save <b>' . self::rs($save) . '</b></span>' . $perMl . '</div>'
            . '<ul class="gpts"><li>📦 Comes in the same parcel · no extra delivery charge</li>'
            . '<li>⏰ This price is only on this link, till ' . self::e($expires) . '</li>'
            . '<li>🔁 Don\'t like it? Exchange it easily</li></ul>'
            . ((int) ($g['max'] ?? 1) > 1 ? '<p class="gh" id="g-hint">Want more? Tap <b>+ Add</b>: up to ' . (int) $g['max'] . ' gifts, each ' . $ml . ' ml at ' . self::rs($add0) . '.</p>' : (count($g['picks']) > 1 ? '<p class="gh" id="g-hint">Tap another perfume to change your gift.</p>' : ''))
            . '<button type="button" class="glink" id="g-rm">Remove the gift</button></div>'
            . '<div id="g-off" hidden><p class="sub" id="g-held"></p>'
            . '<button type="button" class="btn pri sm" id="g-add">🎁 Add it back with one tap</button></div></div>'
            . '<div class="gask" id="g-ask" hidden role="dialog" aria-modal="true" aria-labelledby="g-askt"><div class="gbox"><div class="gem">🎁</div><h3 id="g-askt">Are you sure?</h3><p id="g-askp"></p>'
            . '<button type="button" class="btn pri" id="g-keep">🎁 Keep my gift</button><button type="button" class="glink" id="g-yes">Remove anyway</button></div></div>';
    }

    /** /pay/r: a page reloaded after its link was hidden from the address bar: open this tab's own link again. */
    private static function back(): never
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<p style="font-family:sans-serif;padding:24px">Opening your payment link...</p>'
            . '<script>try{var k=sessionStorage.getItem("tmpay_t");if(k&&/^[a-z0-9]{6,40}$/.test(k)){location.replace("/pay/"+k)}else{document.body.innerHTML="<p style=\'font-family:sans-serif;padding:24px\'>Please open the payment link again from your WhatsApp or SMS.</p>"}}catch(e){}</script>';
        exit;
    }

    private static function js(string $token, ?array $gift = null): string
    {
        $t = json_encode($token);
        $gj = json_encode($gift, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return <<<JS
(function(){
var T={$t},G={$gj},SEL=G?[0]:[],LAST=0,ASK=-1,f=document.getElementById('f'),go=document.getElementById('go'),er=document.getElementById('err');
function \$(i){return document.getElementById(i)}
var pin=\$('a-pincode'),city=\$('a-city'),st=\$('a-state');
function mark(id,msg){var el=\$(id);if(!el)return;var em=el.parentNode.querySelector('em');el.parentNode.className='fld'+(msg?' bad':'');if(em)em.textContent=msg||''}
function clear(){['a-name','a-line1','a-line2','a-pincode','a-city','a-state','a-email'].forEach(function(i){mark(i,'')});er.textContent='';er.className='err'}
function setState(name){if(!name)return;var o=[].slice.call(st.options).filter(function(x){return x.value.toLowerCase()===name.toLowerCase()})[0];if(!o){o=document.createElement('option');o.textContent=name;st.appendChild(o)}st.value=o.value||o.textContent}
pin.addEventListener('input',function(){pin.value=pin.value.replace(/\\D/g,'').slice(0,6);if(pin.value.length===6){fetch('/tm-checkout/pincode?pin='+pin.value,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){if(j&&j.ok){city.value=j.city||city.value;setState(j.state)}}).catch(function(){})}});
function esc(x){return String(x).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})}
function rs(n){n=Math.round(n*100)/100;return '\u20b9'+n.toLocaleString('en-IN',{minimumFractionDigits:n%1?2:0,maximumFractionDigits:2})}
function gRow(P){var sv=P.mrp-P.add,off=P.mrp>P.add?Math.round(sv*100/P.mrp):0,ml=G.ml||1;
 return '<div class="ghead"><b>🎁 '+esc(P.n)+'</b><span class="gpr2">'+(sv>0?'<s>'+rs(P.mrp)+'</s>':'')+'<b>'+rs(P.add)+'</b></span></div>'
 +'<small>'+ml+' ml · Complimentary gift'+(off>0?' <span class="gtag">'+off+'% OFF</span>':'')+'</small>'
 +(sv>0?'<div class="gnote">Normally <s>'+rs(P.mrp)+'</s>, yours for just <b>'+rs(P.add)+'</b> <span class="gsave">You save '+rs(sv)+'</span></div>':'')
 +'<ul class="gticks"><li>💛 Picked for you because you love <b>'+esc(P.b)+'</b></li><li>✓ Full '+ml+' ml bottle, same quality as your order</li>'
 +(sv>0?'<li>✓ Only ₹'+Math.round(P.add/ml)+'/ml <s>normally ₹'+Math.round(P.mrp/ml)+'/ml</s></li>':'')
 +'<li>✓ Same parcel · no extra delivery charge</li></ul>'}
function gAdd(){var a=0;SEL.forEach(function(i){a+=G.picks[i].add});return a}
function gLine(i){var P=G.picks[i];return '<div class="it grow">'+(P.t?'<img src="'+esc(P.t)+'" alt="" width="56" height="56" loading="lazy" decoding="async">':'<span class="ph"></span>')+'<div class="in">'+gRow(P)+'<button type="button" class="gx" data-rm="'+i+'">✕ Remove gift</button></div></div>'}
function gPaint(){if(!G)return;var add=gAdd(),pay=rs(G.pay+add),on=SEL.length>0;
 \$('amt').textContent=pay;\$('gol').textContent='Pay '+pay+' securely';\$('ot').textContent=rs(G.total+add);if(\$('pn'))\$('pn').textContent=pay;\$('st').textContent=rs(G.sub+add);
 \$('g-rows').innerHTML=SEL.map(gLine).join('');\$('g-rm').textContent=SEL.length>1?'Remove all gifts':'Remove the gift';\$('g-on').hidden=!on;\$('g-off').hidden=on;\$('gift').className='card gift'+(on?'':' off');
 var P=G.picks[on?SEL[0]:LAST],sv=0;SEL.forEach(function(i){sv+=G.picks[i].mrp-G.picks[i].add});
 \$('g-msg').innerHTML=(G.who?esc(G.who)+', you':'You')+' chose <b>'+esc(P.b)+'</b>, so we picked <b>'+esc(P.n)+'</b> just for you: a perfume with the same vibe, at a special thank-you price 💛';
 \$('g-sv').hidden=sv<=0;\$('g-sv').innerHTML='You save <b>'+rs(sv)+'</b>'+(SEL.length>1?' on '+SEL.length+' gifts':'');
 \$('g-ml').innerHTML='Just <b>₹'+Math.round(P.add/G.ml)+'/ml</b>'+(P.mrp>P.add?' <s>normally ₹'+Math.round(P.mrp/G.ml)+'/ml</s>':'');
 var L=G.picks[LAST];\$('g-held').innerHTML='Your <b>'+esc(L.n)+'</b> ('+G.ml+' ml'+(L.mrp>L.add?', worth '+rs(L.mrp):'')+') for just <b>'+rs(L.add)+'</b> is still held for you. Add it back with one tap 🎁';
 if(\$('g-hint')&&G.max>1)\$('g-hint').innerHTML=SEL.length>=G.max?'✓ '+SEL.length+' of '+G.max+' gifts added (the most on one order).':'Want more? Tap <b>+ Add</b>: up to '+G.max+' gifts, each '+G.ml+' ml at '+rs(P.add)+'. <b>'+SEL.length+' of '+G.max+'</b> added.';
 [].forEach.call(document.querySelectorAll('#g-list .gp'),function(b){var i=+b.getAttribute('data-i'),o=SEL.indexOf(i)>-1,full=!o&&SEL.length>=G.max;b.className='gp'+(o?' sel':'')+(full?' full':'');b.setAttribute('aria-pressed',o?'true':'false');var t=b.querySelector('.gadd');if(t)t.textContent=o?'✓ Added':(G.max>1?'+ Add':'Choose')})}
function gAsk(i){var a=\$('g-ask');ASK=i;a.hidden=i<0;if(i>=0){var P=G.picks[i],w=0,p=0;SEL.forEach(function(x){w+=G.picks[x].mrp;p+=G.picks[x].add});\$('g-askp').innerHTML=SEL.length>1?'You would miss <b>'+SEL.length+' gift perfumes</b> ('+G.ml+' ml each, worth '+rs(w)+') for only <b>'+rs(p)+'</b>. We picked them just for you.':'You would miss <b>'+esc(P.n)+'</b> ('+G.ml+' ml'+(P.mrp>P.add?', worth '+rs(P.mrp):'')+') for only <b>'+rs(P.add)+'</b>. We picked it just for you.';\$('g-keep').focus()}}
function gDrop(i){LAST=i;SEL=SEL.filter(function(x){return x!==i});gPaint()}
function gRemove(i){if(SEL.length<=1){gAsk(i)}else{gDrop(i)}}
function gDots(){var d=\$('g-dots');if(!d)return;var l=\$('g-list'),n=d.children.length,k=Math.min(n-1,Math.round(l.scrollLeft/Math.max(1,l.scrollWidth-l.clientWidth)*(n-1)));[].forEach.call(d.children,function(x,j){x.className=j===k?'on':''})}
if(G){\$('g-list').addEventListener('scroll',gDots,{passive:true});gDots();\$('g-list').addEventListener('click',function(e){var b=e.target.closest('.gp');if(!b)return;var i=+b.getAttribute('data-i');
  if(SEL.indexOf(i)>-1){gRemove(i);return}
  if(G.max<=1){SEL=[i]}else if(SEL.length<G.max){SEL.push(i)}else{var h=\$('g-hint');if(h){h.className='gh bump';setTimeout(function(){h.className='gh'},600)}return}
  gPaint()});
 \$('g-rows').addEventListener('click',function(e){var b=e.target.closest('[data-rm]');if(b)gRemove(+b.getAttribute('data-rm'))});
 \$('g-rm').addEventListener('click',function(){if(SEL.length)gAsk(SEL[0])});
 \$('g-keep').addEventListener('click',function(){gAsk(-1)});
 \$('g-yes').addEventListener('click',function(){var i=ASK;gAsk(-1);if(SEL.length<=1){gDrop(i)}else{LAST=SEL[0];SEL=[];gPaint()}});
 \$('g-ask').addEventListener('click',function(e){if(e.target===this)gAsk(-1)});
 document.addEventListener('keydown',function(e){if(e.key==='Escape'&&!\$('g-ask').hidden)gAsk(-1)});
 \$('g-add').addEventListener('click',function(){SEL=[LAST];gPaint()});gPaint()}
function show(msg){er.textContent=msg;er.className='err on';er.scrollIntoView({block:'center',behavior:'smooth'})}
f.addEventListener('submit',function(e){
 e.preventDefault();clear();
 var d={t:T,website:\$('website').value,name:\$('a-name').value.trim(),line1:\$('a-line1').value.trim(),line2:\$('a-line2').value.trim(),pincode:pin.value.trim(),city:city.value.trim(),state:st.value,email:\$('a-email').value.trim(),gift:G?SEL.map(function(i){return G.picks[i].v}):[]};
 var bad=0;
 if(d.name.length<2){mark('a-name','Enter your name.');bad++}
 if(d.line1.length<8){mark('a-line1','Enter your full address.');bad++}
 if(!/^[1-9][0-9]{5}\$/.test(d.pincode)){mark('a-pincode','Enter a 6-digit pincode.');bad++}
 if(!d.city){mark('a-city','Enter your city.');bad++}
 if(!d.state){mark('a-state','Choose your state.');bad++}
 if(d.email&&!/^[^@\\s]+@[^@\\s]+\\.[^@\\s]+\$/.test(d.email)){mark('a-email','This email does not look right.');bad++}
 if(bad){var first=document.querySelector('.fld.bad input,.fld.bad select');if(first){first.focus()}return}
 try{if(window.tmPixelPayment&&window.TMPX_PAYINFO){window.tmPixelPayment(window.TMPX_PAYINFO)}}catch(x){}
 var label=go.innerHTML;go.disabled=true;go.innerHTML='<span class="sp"></span>Please wait...';
 fetch('/tm-pay/start',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-TM-Checkout':'1'},body:JSON.stringify(d)})
 .then(function(r){return r.json().catch(function(){return {ok:false,error:'Please try again.'}})})
 .then(function(j){
  if(j&&j.ok&&j.action&&j.action.url){go.innerHTML='<span class="sp"></span>Opening payment...';location.href=j.action.url;return}
  if(j&&j.state){location.reload();return}
  var m={name:'a-name',line1:'a-line1',line2:'a-line2',pincode:'a-pincode',city:'a-city',state:'a-state',email:'a-email'};
  if(j&&j.fields){Object.keys(j.fields).forEach(function(k){mark(m[k],j.fields[k])})}
  show((j&&j.error)||'Something went wrong. Please try again.');go.disabled=false;go.innerHTML=label})
 .catch(function(){show('No internet connection. Please try again.');go.disabled=false;go.innerHTML=label});
});
window.addEventListener('pageshow',function(ev){if(ev.persisted&&go){go.disabled=false}});
})();
JS;
    }

    /** The whole HTML document: header, content, inline styles and script. */
    private static function shell(string $title, string $body, int $status = 200, bool $test = false, string $js = ''): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: same-origin');
        $css = <<<'CSS'
@font-face{font-family:Fredoka;font-weight:600;font-display:swap;src:url(/cdn/fonts/fredoka_n6.woff2) format('woff2')}
@font-face{font-family:Fredoka;font-weight:700;font-display:swap;src:url(/cdn/fonts/fredoka_n7.woff2) format('woff2')}
@font-face{font-family:Figtree;font-weight:400;font-display:swap;src:url(/cdn/fonts/figtree_n4.woff2) format('woff2')}
@font-face{font-family:Figtree;font-weight:700;font-display:swap;src:url(/cdn/fonts/figtree_n7.woff2) format('woff2')}
@font-face{font-family:Figtree;font-weight:800;font-display:swap;src:url(/cdn/fonts/figtree_n8.woff2) format('woff2')}
:root{--or:#FF7A2F;--or2:#E8590C;--or3:#C94C0A;--orsoft:#FFF1E6;--peach:#FFE3CC;--ink:#2B2622;--mute:#7A6E64;--bg:#FFF8F1;--card:#fff;--line:#F0E4D8;--line2:#E6D5C5;--green:#0E8A4A;--gbg:#E5F7EC;--bad:#B42318;--badbg:#FDE8E6;--warn:#FFF4DE;
 --grad:linear-gradient(135deg,#FF8F45 0%,#FF6A1F 55%,#E8590C 100%);--sh:0 1px 2px rgba(120,60,10,.06),0 12px 32px -18px rgba(150,70,10,.35);--h:Fredoka,Figtree,system-ui,sans-serif}
*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}
body{margin:0;color:var(--ink);font:400 15px/1.45 Figtree,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;min-height:100vh;background:radial-gradient(800px 380px at 100% -10%,#FFE6D3 0%,transparent 60%),radial-gradient(600px 340px at -10% 40%,#FFF0E3 0%,transparent 60%),var(--bg);background-attachment:fixed}
.top{background:rgba(255,255,255,.9);-webkit-backdrop-filter:blur(12px);backdrop-filter:blur(12px);border-bottom:1px solid var(--line);position:sticky;top:0;z-index:5}
.top div{max-width:560px;margin:0 auto;padding:11px 16px;display:flex;justify-content:space-between;align-items:center;gap:10px}
.logo{font:700 21px var(--h);color:var(--ink);display:flex;align-items:center;white-space:nowrap;min-width:0;overflow:hidden}
@media(max-width:360px){.sec{padding:5px 8px;font-size:11px}.logo img{max-width:140px}}.logo img{display:block;height:36px;width:auto;max-width:180px}
.sec{font-size:12px;font-weight:800;color:var(--green);background:var(--gbg);border-radius:999px;padding:6px 11px;white-space:nowrap}
.test{background:var(--bad);color:#fff;text-align:center;font-weight:700;font-size:13px;padding:6px}
main{max-width:560px;margin:0 auto;padding:14px 12px 44px;display:grid;grid-template-columns:minmax(0,1fr);gap:14px}
main>*{min-width:0}
@keyframes rise{from{opacity:0;transform:translateY(10px)}}
@keyframes shine{0%{left:-45%}55%,100%{left:120%}}
@keyframes spin{to{transform:rotate(360deg)}}
@keyframes pop{from{transform:scale(.3);opacity:0}to{transform:scale(1);opacity:1}}
.hero{position:relative;overflow:hidden;border-radius:24px;padding:20px 18px 16px;background:var(--grad);color:#fff;box-shadow:0 20px 40px -22px rgba(232,89,12,.9);animation:rise .45s both}
.hero:before,.hero:after{content:"";position:absolute;border-radius:50%;background:rgba(255,255,255,.12)}
.hero:before{width:200px;height:200px;top:-90px;right:-60px}.hero:after{width:140px;height:140px;bottom:-70px;left:-40px}
.hero>*{position:relative;z-index:1}
.hero .hi{display:inline-block;background:rgba(255,255,255,.2);border-radius:999px;padding:3px 11px;font-weight:700;font-size:13px}
.hero h1{margin:8px 0 2px;font:700 26px/1.15 var(--h)}
.hero p{margin:0;opacity:.95;font-weight:600;font-size:14px}
.amt{margin-top:14px;background:#fff;color:var(--ink);border-radius:16px;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;box-shadow:0 10px 20px -12px rgba(0,0,0,.35)}
.amt small{font-size:12px;font-weight:800;color:var(--mute);text-transform:uppercase;letter-spacing:.5px}
.amt b{font:700 30px var(--h);color:var(--or2)}
.steps{display:flex;gap:6px;margin-top:12px;font-size:12px;font-weight:700}
.steps span{flex:1;display:flex;align-items:center;gap:6px;background:rgba(255,255,255,.16);border-radius:10px;padding:6px 8px;white-space:nowrap}
.steps span.on{background:#fff;color:var(--or3)}
.steps i{width:18px;height:18px;border-radius:50%;display:grid;place-items:center;font:700 11px var(--h);font-style:normal;background:rgba(255,255,255,.3)}
.steps span.on i{background:var(--grad);color:#fff}
.card{background:var(--card);border-radius:22px;padding:18px 16px;border:1px solid var(--line);box-shadow:var(--sh);animation:rise .45s .06s both}
.card+.card{animation-delay:.12s}
h2{margin:0 0 12px;font:600 19px var(--h);display:flex;gap:9px;align-items:center;flex-wrap:wrap}
h2 .ic{width:32px;height:32px;border-radius:10px;background:var(--orsoft);display:grid;place-items:center;font-style:normal;font-size:16px}
h2 span{font:700 13px Figtree,system-ui,sans-serif;color:var(--or3);background:var(--orsoft);border-radius:8px;padding:2px 8px}
.sub{margin:-4px 0 14px;color:var(--mute);font-size:13.5px}
.it{display:flex;gap:12px;align-items:center;padding:11px 0;border-top:1px dashed var(--line2)}.it:first-of-type{border-top:0}
.it img,.ph{width:60px;height:60px;border-radius:14px;object-fit:cover;background:#FBF1E7;flex:none;display:block;border:1px solid var(--line)}
.in{flex:1;min-width:0}.in b{display:block;font-size:14px;line-height:1.3}.in small{display:block;color:var(--mute);font-size:12.5px}
.pr{font:600 16px var(--h);white-space:nowrap}
.tot{border-top:1.5px dashed var(--line2);margin-top:4px;padding-top:9px}
.r{display:flex;justify-content:space-between;padding:3px 0}.r.g{color:var(--green);font-weight:700}.r.t{font-weight:800;font-size:15px;padding-top:8px;align-items:baseline}.r.t span:last-child{font:700 22px var(--h)}
.pay{margin-top:12px;display:grid;grid-template-columns:1fr 1fr;gap:10px}
.pay div{background:var(--gbg);border-radius:14px;padding:10px 12px}.pay .bal{background:#F7F1EB}
.pay span{display:block;font-size:11.5px;color:var(--mute);font-weight:800;text-transform:uppercase;letter-spacing:.4px}.pay b{font:700 22px var(--h);color:var(--green)}.pay .bal b{color:var(--ink)}
.r.gf{color:var(--or3);font-weight:700}
.grow{background:#FFF8F1;border-radius:14px;padding:11px 8px;margin-top:4px;border-top:0}
.grow{align-items:flex-start}
.ghead{display:flex;justify-content:space-between;gap:8px;align-items:baseline}.ghead>b{font-size:14px;line-height:1.3}
.gpr2{display:flex;flex-direction:column;align-items:flex-end;line-height:1.1;white-space:nowrap}.gpr2 s{color:var(--mute);font-size:12px}.gpr2 b{font:600 16px var(--h);color:var(--or2)}
.gtag{font-style:normal;font-size:10.5px;font-weight:800;color:#fff;background:var(--green);border-radius:6px;padding:1px 6px;margin-left:3px}
.gnote{margin-top:7px;font-size:13px;line-height:1.4;color:var(--ink)}.gnote s{color:var(--mute)}.gnote b{color:var(--or2)}
.gnote b,.gticks b{display:inline;font-size:inherit}
.gsave{display:inline-block;font-size:11.5px;font-weight:800;color:var(--green);background:var(--gbg);border-radius:6px;padding:1px 6px}
.gticks{list-style:none;margin:7px 0 0;padding:0;display:grid;gap:3px;font-size:12.5px;color:#5A4E45}.gticks s{color:var(--mute)}
.gx{margin-top:5px;background:#fff;border:1.5px solid var(--line2);border-radius:999px;padding:4px 11px;font:700 12.5px Figtree,system-ui,sans-serif;color:var(--bad);cursor:pointer}
.gift{border:2px dashed #FFB27F;background:linear-gradient(180deg,#FFF6EE,#fff 60%);position:relative}
.gift.off{border-style:solid;border-color:var(--line);background:var(--card)}
.grib{display:inline-block;background:var(--grad);color:#fff;font-weight:800;font-size:12px;border-radius:999px;padding:4px 11px;margin-bottom:10px;letter-spacing:.2px}
.gift.off .grib{background:#EDE3D9;color:var(--mute)}
.gl{display:flex;gap:8px;overflow-x:auto;scroll-snap-type:x mandatory;-webkit-overflow-scrolling:touch;scrollbar-width:none;margin:0 -16px;padding:6px 16px 8px;scroll-padding:0 16px}
.gl::-webkit-scrollbar{display:none}
.gl .gp{flex:0 0 31%;scroll-snap-align:start}
.gsl{position:relative}
.gsl:after{content:"";position:absolute;top:0;bottom:0;right:-16px;width:26px;background:linear-gradient(90deg,rgba(255,248,241,0),#FFF8F1);pointer-events:none}
.gswipe{display:flex;justify-content:center;align-items:center;gap:5px;margin:2px 0 0;font-size:12px;font-weight:700;color:var(--mute)}
.gdots{display:flex;justify-content:center;gap:5px;margin-top:6px}.gdots i{width:6px;height:6px;border-radius:50%;background:#E6D5C5}.gdots i.on{background:var(--or);width:16px;border-radius:4px}
.gp{position:relative;display:flex;flex-direction:column;align-items:center;gap:4px;min-width:0;text-align:center;font:inherit;color:inherit;background:#fff;border:1.5px solid var(--line2);border-radius:14px;padding:7px 6px 8px;cursor:pointer;transition:border-color .15s,box-shadow .15s}
.gp.sel{border-color:var(--or);box-shadow:0 0 0 3px rgba(255,122,47,.16);background:#FFFAF5}
.gim{position:relative;display:block;width:100%}
.gim img,.gim .ph{width:100%;aspect-ratio:4/5;height:auto;border-radius:10px;object-fit:cover;background:#FBF1E7;display:block;border:0}
.goff{position:absolute;left:4px;bottom:4px;font-style:normal;font-size:10px;font-weight:800;color:#fff;background:var(--green);border-radius:6px;padding:1px 5px}
.gn{font-size:12.5px;line-height:1.25;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:2.5em;width:100%}
.gpr{display:flex;flex-direction:column;align-items:center;line-height:1.1}.gpr s{color:var(--mute);font-size:11px}.gpr b{font:700 16px var(--h);color:var(--or2)}
.gk{position:absolute;top:-5px;right:-5px;width:22px;height:22px;border-radius:50%;background:#fff;border:2px solid var(--line2);display:grid;place-items:center}
.gp.sel .gk{background:var(--grad);border-color:#fff}.gp.sel .gk:after{content:"";width:8px;height:4px;border:2.5px solid #fff;border-top:0;border-right:0;transform:translateY(-1px) rotate(-45deg)}
.gadd{margin-top:3px;font-size:11.5px;font-weight:800;color:var(--or3);background:var(--orsoft);border-radius:999px;padding:2px 8px}
.gp.sel .gadd{color:#fff;background:var(--green)}
.gp.full{opacity:.55}
.gh.bump{color:var(--bad);font-weight:700}
.gval{display:flex;flex-wrap:wrap;justify-content:center;gap:6px 14px;margin:11px 0 0;font-size:13.5px}
.gval #g-sv{color:var(--green);font-weight:700}.gval s{color:var(--mute);font-weight:400}
.gpts{list-style:none;margin:10px 0 0;padding:10px 12px;background:#FFF9F3;border:1px solid var(--line);border-radius:12px;display:grid;gap:5px;font-size:12.5px;font-weight:600;color:#5A4E45}
.gbow{position:absolute;top:-14px;right:14px;font-size:28px;line-height:1;transform:rotate(12deg)}
.gift.off .gbow{display:none}
.btn.sm{font-size:16px;padding:13px;animation:none}
.gask{position:fixed;inset:0;z-index:50;background:rgba(43,38,34,.45);display:flex;align-items:flex-end;justify-content:center;padding:12px}
.gbox{background:#fff;border-radius:22px;padding:22px 18px 14px;width:100%;max-width:420px;text-align:center;box-shadow:0 20px 50px -20px rgba(0,0,0,.5);animation:rise .25s both}
.gbox h3{font:700 22px var(--h);margin:6px 0}.gbox p{color:var(--mute);margin:0 0 14px;font-size:14.5px}.gem{font-size:40px;line-height:1}
@media(min-width:600px){.gask{align-items:center}}
.gh{color:var(--mute);font-size:12.5px;margin:9px 0 0;text-align:center}
.glink{display:block;margin:10px auto 0;background:none;border:0;color:var(--mute);font:600 13.5px Figtree,system-ui,sans-serif;text-decoration:underline;cursor:pointer;padding:6px}
[hidden]{display:none!important}
.fld{margin-bottom:13px}.fld label{display:block;font-weight:700;font-size:13px;margin-bottom:5px}.fld label small{font-weight:400;color:var(--mute)}
input,select{width:100%;border:1.5px solid var(--line2);border-radius:14px;padding:12px 13px;font:inherit;font-size:16px;background:#FFFCF9;color:var(--ink);min-height:48px;transition:border-color .15s,box-shadow .15s,background .15s}
input:hover,select:hover{border-color:#DCC4AE}
input:focus,select:focus{outline:0;border-color:var(--or);background:#fff;box-shadow:0 0 0 4px rgba(255,122,47,.14)}
.fld.bad input,.fld.bad select{border-color:var(--bad);background:#fff8f7}em{display:block;font-style:normal;color:var(--bad);font-size:12.5px;margin-top:4px;font-weight:700}
.ro{border:1.5px dashed var(--line2);background:#FAF5F0;border-radius:14px;padding:12px 13px;color:var(--mute);min-height:48px;font-weight:600}
.two{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.btn{display:flex;align-items:center;justify-content:center;gap:9px;text-align:center;text-decoration:none;border-radius:16px;padding:14px;font:600 17px var(--h);cursor:pointer;background:#fff;color:var(--or3);border:1.5px solid var(--or)}
.btn.pri{position:relative;overflow:hidden;background:var(--grad);color:#fff;border:0;width:100%;font-size:19px;padding:17px;box-shadow:0 14px 28px -12px rgba(232,89,12,.85),inset 0 1px 0 rgba(255,255,255,.25);transition:transform .1s,filter .15s;animation:beat 2.4s ease-in-out infinite}
.btn.pri:after{content:"";position:absolute;top:0;bottom:0;width:30%;left:-40%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.45),transparent);animation:shine 2.6s ease-in-out infinite}
.btn.pri:hover{filter:brightness(1.05)}.btn.pri:active{transform:scale(.98)}
.btn.pri .ar{transition:transform .2s}.btn.pri:hover .ar{transform:translateX(4px)}
.btn:disabled{opacity:.6;cursor:not-allowed;animation:none}.btn:disabled:after{display:none}
.sp{width:18px;height:18px;border-radius:50%;border:2.5px solid rgba(255,255,255,.45);border-top-color:#fff;animation:spin .7s linear infinite}
@keyframes beat{0%,100%{transform:scale(1)}8%{transform:scale(1.02)}16%{transform:scale(1)}}
.logos{display:flex;flex-wrap:wrap;gap:6px;justify-content:center;margin-top:12px}
.logos span{border:1px solid var(--line);border-radius:8px;padding:3px 9px;font-size:11.5px;font-weight:800;color:var(--mute);background:#fff}
.fine{color:var(--mute);font-size:12.5px;text-align:center;margin:10px 0 0}.fine.c{margin:0}
.trust{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.trust span{display:flex;flex-direction:column;align-items:center;gap:5px;font-size:11.5px;font-weight:700;color:var(--mute);text-align:center}
.trust i{width:40px;height:40px;border-radius:13px;background:#fff;border:1px solid var(--line);display:grid;place-items:center;font-style:normal;font-size:18px;box-shadow:var(--sh)}
.err{display:none;background:var(--badbg);color:var(--bad);border-radius:12px;padding:10px 12px;margin-bottom:12px;font-weight:700;font-size:13.5px}.err.on{display:block}
.fail{background:var(--badbg);color:var(--bad);border-radius:14px;padding:12px 14px;font-weight:700}
.warn{background:var(--warn);border-radius:14px;padding:12px 14px;font-weight:700;border:1px dashed #F1C27D}
.msg{background:var(--card);border-radius:24px;padding:34px 20px;text-align:center;border:1px solid var(--line);box-shadow:var(--sh);animation:rise .45s both}
.msg h1{font:700 26px var(--h);margin:10px 0 6px}.msg p{color:var(--mute);margin:8px 0}
.msg .em{font-size:46px;line-height:1}
.msg.ok{background:var(--grad);color:#fff;border:0;box-shadow:0 22px 44px -22px rgba(232,89,12,.9)}.msg.ok p{color:#fff;opacity:.95}
.msg.ok .btn{background:#fff;color:var(--or3);border:0;max-width:320px;margin:14px auto 0}
.msg.ok a.wa{color:#fff}
.tick{width:84px;height:84px;border-radius:50%;background:#fff;margin:0 auto;display:grid;place-items:center;animation:pop .6s cubic-bezier(.2,1.5,.4,1) both;box-shadow:0 0 0 10px rgba(255,255,255,.18),0 0 0 22px rgba(255,255,255,.08)}
.tick path{stroke-dasharray:30;stroke-dashoffset:30;animation:draw .55s .35s ease-out forwards}
@keyframes draw{to{stroke-dashoffset:0}}
a.wa{display:inline-flex;align-items:center;gap:7px;color:#fff;background:#1FB855;border-radius:14px;padding:11px 18px;font-weight:800;text-decoration:none;box-shadow:0 10px 22px -12px rgba(31,184,85,.8)}
.wap{text-align:center;margin:0}
.msg.ok a.wa{background:rgba(255,255,255,.18)}
.conf{position:fixed;inset:0;pointer-events:none;overflow:hidden;z-index:60}
.conf i{position:absolute;top:-16px;width:9px;height:15px;border-radius:2px;animation:fall linear forwards}
@keyframes fall{to{transform:translateY(106vh) rotate(760deg)}}
@media(min-width:600px){main{padding-top:26px}}
@media(prefers-reduced-motion:reduce){*,*:before,*:after{animation:none!important;transition:none!important}.tick path{stroke-dashoffset:0}}
CSS;
        if (str_contains($body, 'class="msg ok"')) {
            $js .= '(function(){if(window.matchMedia&&matchMedia("(prefers-reduced-motion: reduce)").matches)return;var c=document.createElement("div");c.className="conf";var col=["#FF7A2F","#FFD23F","#0E8A4A","#E8590C","#FF9EC4"];for(var i=0;i<60;i++){var p=document.createElement("i");p.style.left=Math.random()*100+"%";p.style.background=col[i%5];p.style.animationDuration=(1.6+Math.random()*1.6)+"s";p.style.animationDelay=Math.random()*.5+"s";c.appendChild(p)}document.body.appendChild(c);setTimeout(function(){c.remove()},4500)})();';
        }
        $banner = $test ? '<div class="test">TEST PAYMENTS - no real money</div>' : '';
        // the link token opens the order: keep it out of the address bar before the Meta / Google pixels read it
        $hide = '<script>try{var m=location.pathname.match(/^\/pay\/([a-z0-9]{6,40})$/);if(m&&m[1]!=="r"){sessionStorage.setItem("tmpay_t",m[1]);history.replaceState(null,"","/pay/r")}}catch(e){}</script>';
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' . $hide . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
            . '<meta name="robots" content="noindex, nofollow"><meta name="theme-color" content="#FF7A2F"><title>' . self::e($title . ' - ' . self::BRAND) . '</title>'
            . '<link rel="preload" href="/cdn/fonts/figtree_n4.woff2" as="font" type="font/woff2" crossorigin><style>' . $css . '</style>' . PixelFront::tags() . (Front::isAdmin() ? '' : GaFront::tags()) . '</head><body>'
            . '<div class="top"><div><span class="logo">' . (($lg = CheckoutFront::logo()) !== '' ? '<img src="' . self::e($lg) . '" alt="' . self::e(self::BRAND) . '" height="34">' : self::e(self::BRAND)) . '</span><span class="sec">&#128274; Secure payment</span></div></div>' . $banner
            . '<main>' . $body . '</main>' . ($js !== '' ? '<script>' . $js . '</script>' : '') . '</body></html>';
        exit;
    }

    // ------------------------------------------------------------------ plumbing

    /** POSTs must come from our own page: custom header + same site. */
    private static function guardPost(): void
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $okOrigin = $origin === '' || strtolower((string) parse_url($origin, PHP_URL_HOST) . ((($p = parse_url($origin, PHP_URL_PORT)) ? ':' . $p : ''))) === $host;
        if (($_SERVER['HTTP_X_TM_CHECKOUT'] ?? '') !== '1' || !$okOrigin) {
            self::json(['ok' => false, 'error' => 'Please refresh the page and try again.'], 403);
        }
    }

    private static function body(): array
    {
        $j = json_decode((string) file_get_contents('php://input'), true);
        return is_array($j) ? $j : [];
    }

    private static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}