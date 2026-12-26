<?php
// Pickup day: split sheets for shared items, marking orders paid, and the pickup email.
declare(strict_types=1);

const PAID_METHODS = ['check' => 'Check', 'venmo' => 'Venmo', 'paypal' => 'PayPal', 'cash' => 'Cash'];

/**
 * An amount as you would read it off a kitchen scale or measuring jug.
 *   3.33 lb  -> "3 lb 5.3 oz · 1,510 g"
 *   0.5 gal  -> "2 qt · 8 cups"
 *   12 oz    -> "340 g"
 */
function scale_text(float $amount, string $unit): string
{
    if ($unit === 'lb') {
        // Round to a tenth of an ounce first, so 2.999 lb reads "3 lb 0 oz" and not "2 lb 16 oz".
        $ounces = round($amount * 16, 1);
        $pounds = (int) floor($ounces / 16);
        return $pounds . ' lb ' . fmt_amount($ounces - $pounds * 16) . ' oz · ' . number_format($amount * 453.592) . ' g';
    }
    if ($unit === 'gal') {
        return fmt_amount($amount * 4) . ' qt · ' . fmt_amount($amount * 16) . ' cups';
    }
    if ($unit === 'oz') {
        return number_format($amount * 28.3495) . ' g';
    }
    return '';
}

/** The shared items on a month's order, in name order, each with who gets how much. */
function split_sheets(array $cycle): array
{
    $shares = shares_on_order((int) $cycle['id']);
    usort($shares, fn(array $a, array $b): int => strcasecmp($a['product_title'], $b['product_title']));
    return $shares;
}

/**
 * Marks a household's order for a month paid (by check, venmo or cash), or not paid when
 * $method is null. Only for a locked or closed month. Returns false if nothing was changed.
 */
function order_set_paid(array $cycle, int $householdId, ?string $method): bool
{
    if (!in_array($cycle['status'], ['locked', 'closed'], true)) {
        return false;
    }
    if ($method !== null && !isset(PAID_METHODS[$method])) {
        return false;
    }
    if (!q('SELECT 1 FROM households WHERE id = ?', [$householdId])->fetchColumn()) {
        return false;
    }
    // A household that is only on a share has no order of its own yet; this makes one to hold the payment.
    $order = household_order((int) $cycle['id'], $householdId);
    q('UPDATE orders SET paid_at = ?, paid_method = ? WHERE id = ?',
        [$method === null ? null : now_utc(), $method, $order['id']]);
    return true;
}

/** "check", "Venmo", "PayPal" or "cash", as it reads in the middle of a sentence. */
function paid_how(?string $method): string
{
    if ($method === 'venmo' || $method === 'paypal') {
        return PAID_METHODS[$method]; // names, so they keep their capitals
    }
    return isset(PAID_METHODS[(string) $method]) ? (string) $method : 'other means';
}

/** "Paid by Venmo on Dec 16", for pages and emails. */
function paid_text(string $paidAt, ?string $method): string
{
    return 'Paid by ' . paid_how($method) . ' on ' . fmt_local($paidAt, 'M j');
}

/** The Venmo handle from Settings, tidied ("@Brent-S " -> "Brent-S"), or '' if none is set. */
function venmo_handle(): string
{
    return preg_replace('/[^A-Za-z0-9_-]/', '', (string) setting('venmo_handle', ''));
}

/** A link that opens Venmo ready to pay the group this amount, or null if no handle is set. */
function venmo_link(int $cents, string $note): ?string
{
    $handle = venmo_handle();
    if ($handle === '') {
        return null;
    }
    return 'https://venmo.com/' . $handle . '?txn=pay&amount=' . number_format($cents / 100, 2, '.', '')
        . '&note=' . rawurlencode($note);
}

/**
 * The PayPal.Me name from Settings ("BrentHefley"), or '' if none is set. A whole link
 * pasted into the box (https://www.paypal.com/paypalme/BrentHefley) is cut down to the name.
 */
function paypal_handle(): string
{
    return paypal_handle_from((string) setting('paypal_handle', ''));
}

/** Tidies what was typed in the PayPal box: the last part of a link, letters and digits only. */
function paypal_handle_from(string $typed): string
{
    $parts = explode('/', trim(trim($typed), '/'));
    return preg_replace('/[^A-Za-z0-9]/', '', (string) end($parts));
}

/** A PayPal.Me link that opens PayPal ready to pay this amount, or null if no name is set. */
function paypal_link(int $cents): ?string
{
    $handle = paypal_handle();
    if ($handle === '') {
        return null;
    }
    return 'https://www.paypal.com/paypalme/' . $handle . '/' . number_format($cents / 100, 2, '.', '');
}

/**
 * The "how to pay" lines of an email: the ways to pay, then the Venmo and PayPal links, each
 * on a line of its own. PayPal is named only when a PayPal name is set under Settings.
 * $atPickup is false for the email sent after a month is closed, when pickup is over.
 */
function how_to_pay_text(int $due, array $cycle, bool $atPickup = true): string
{
    $venmo = venmo_link($due, config('site_name') . ' ' . $cycle['label']);
    $paypal = paypal_link($due);
    return 'You can pay ' . ($atPickup ? 'at pickup ' : '') . 'by check, Venmo' . ($paypal ? ', PayPal' : '') . " or cash.\n"
        . ($venmo ? "\nMy Venmo link: $venmo\n" : '')
        . ($paypal ? "\nMy PayPal link: $paypal\n" : '');
}

/** Households that would get a pickup email now: something to pay, and not marked paid. */
function pickup_email_households(array $cycle): array
{
    return array_values(array_filter(month_report($cycle)['households'],
        fn(array $h): bool => $h['paid_at'] === null && $h['summary']['due_cents'] > 0));
}

/**
 * Sends each household its pickup email: where and when, what it owes, how to pay, and
 * the order in full. Records when it went out. Returns how many households were emailed.
 */
function pickup_emails_send(array $cycle): int
{
    $households = pickup_email_households($cycle);
    foreach ($households as $h) {
        $due = $h['summary']['due_cents'];
        $month = cycle_month_name($cycle);
        // {first_name} is filled in for each person in the household by email_household().
        // No pickup day here: this reminder goes out after pickup has begun.
        $body = "Hi {first_name},\n\n"
            . "Just a reminder that your $month Hummingbird order is ready to pick up.\n\n"
            . "Your total for $month: " . money($due) . "\n\n"
            . how_to_pay_text($due, $cycle)
            . "\nYour order:\n\n"
            . order_text($h['summary'], "$month Total", 'Share items', true) . "\n"
            . "You can see it any time at " . config('base_url') . "/?a=order\n";
        email_household((int) $h['id'], config('site_name') . " pickup for {$cycle['label']}: " . money($due) . " due", $body, true);
    }
    q('UPDATE cycles SET pickup_emailed_at = ? WHERE id = ?', [now_utc(), $cycle['id']]);
    return count($households);
}

// ---- Past due: a closed month that a household has not been marked paid for ----

/**
 * Every household that still owes for a closed month, newest month first: one row per
 * household and month, as ['cycle' => the month, 'household' => its entry from
 * month_report()]. Pass a month to look at that one only. A month that is not closed has
 * nobody past due: until then payment is simply still expected at pickup.
 */
function past_due(?array $onlyCycle = null): array
{
    // Only closed months where somebody is unpaid are worked out in full, so this stays quick
    // as the years of paid-up months pile up. Someone who is only on a share has no order
    // row until they are marked paid, which is what the second half looks for.
    $cycles = $onlyCycle ? [$onlyCycle] : q(
        "SELECT c.* FROM cycles c WHERE c.status = 'closed' AND (
            EXISTS (SELECT 1 FROM orders o WHERE o.cycle_id = c.id AND o.paid_at IS NULL
                    AND EXISTS (SELECT 1 FROM order_lines l WHERE l.order_id = o.id))
            OR EXISTS (SELECT 1 FROM shares s JOIN share_claims sc ON sc.share_id = s.id
                       JOIN members m ON m.id = sc.member_id
                       WHERE s.cycle_id = c.id AND NOT EXISTS (
                           SELECT 1 FROM orders o WHERE o.cycle_id = c.id
                              AND o.household_id = m.household_id AND o.paid_at IS NOT NULL)))
         ORDER BY c.due_at DESC, c.id DESC")->fetchAll();
    $rows = [];
    foreach ($cycles as $cycle) {
        if ($cycle['status'] !== 'closed') {
            continue;
        }
        // The same test as the pickup reminder: something to pay, and not marked paid.
        foreach (pickup_email_households($cycle) as $h) {
            $rows[] = ['cycle' => $cycle, 'household' => $h];
        }
    }
    return $rows;
}

/**
 * The closed months one household still owes for, newest first, each as
 * ['cycle' => the month, 'due_cents' => what it owes]. For the reminder on My order and
 * the home page. Looked up, never created: a household with nothing on a month has no row.
 */
function past_due_for_household(int $householdId): array
{
    $cycles = q("SELECT c.* FROM cycles c WHERE c.status = 'closed' AND NOT EXISTS (
                     SELECT 1 FROM orders o WHERE o.cycle_id = c.id AND o.household_id = ? AND o.paid_at IS NOT NULL)
                 ORDER BY c.due_at DESC, c.id DESC", [$householdId])->fetchAll();
    $owed = [];
    foreach ($cycles as $cycle) {
        $order = q('SELECT * FROM orders WHERE cycle_id = ? AND household_id = ?', [$cycle['id'], $householdId])->fetch()
            ?: ['id' => 0, 'household_id' => $householdId, 'cycle_id' => $cycle['id']];
        $due = order_summary($order)['due_cents'];
        if ($due > 0) {
            $owed[] = ['cycle' => $cycle, 'due_cents' => $due];
        }
    }
    return $owed;
}

/**
 * The payment reminder at the top of My order and the home page: one line for each closed
 * month the household has not been marked paid for. It stays until the organizer marks the
 * order paid (the "Past Due" list on the organizer's pages). Prints nothing when all is paid.
 */
function past_due_notices(int $householdId): void
{
    foreach (past_due_for_household($householdId) as $owed) {
        $cycle = $owed['cycle'];
        $link = venmo_link($owed['due_cents'], config('site_name') . ' ' . $cycle['label']);
        echo '<p class="notice warn">Your ' . e(cycle_month_name($cycle)) . ' Hummingbird order of '
            . money($owed['due_cents']) . ' has not been marked paid. '
            . ($link ? '<a href="' . e($link) . '">Pay with Venmo</a>, or by check or cash.' : 'You can pay by check, Venmo or cash.')
            . '</p>';
    }
}

/**
 * Sent when a month is closed, to each household that owes something and is not marked
 * paid: what it owes, how to pay, and the order in full. Queued, so they go out a few a
 * minute. Returns how many households were emailed.
 */
function past_due_emails_send(array $cycle): int
{
    $households = pickup_email_households($cycle);
    $month = cycle_month_name($cycle);
    foreach ($households as $h) {
        $due = $h['summary']['due_cents'];
        // {first_name} is filled in for each person in the household by email_household().
        // The wording is Brent's (2026-12-26).
        $body = "Hey {first_name},\n\n"
            . "I've closed out our $month Hummingbird order, and your order isn't marked as paid yet.\n\n"
            . "If you already paid and I forgot to mark it, let me know and I'll get that fixed.\n\n"
            . "Your total for $month was: " . money($due) . "\n\n"
            . how_to_pay_text($due, $cycle, false)
            . "\nYour order:\n\n"
            . order_text($h['summary'], "$month Total", 'Share items', true) . "\n"
            . "You can see it any time at " . config('base_url') . "/?a=household&show=orders#previous-orders\n";
        email_household((int) $h['id'], "Hummingbird order for {$cycle['label']}: " . money($due) . " still due", $body, true);
    }
    return count($households);
}

/**
 * The "order placed" email for one household. It goes out once the organizer has placed the
 * order with Hummingbird and entered what Hummingbird confirmed (anything out of stock, any
 * changed price), so the figures in it are the real ones. $h is one household from
 * month_report(). $note is the organizer's own paragraph for this month, or '' for none.
 */
function order_placed_text(array $cycle, array $h, string $note): string
{
    $due = $h['summary']['due_cents'];
    $month = cycle_month_name($cycle);
    if ($due === 0) {
        $money = "Nothing is due: everything on your order was out of stock this month.\n";
    } elseif ($h['paid_at'] !== null) {
        $money = "Your total for $month is " . money($due) . ", and it is marked as paid. Thank you!\n";
    } else {
        $money = "Your total for $month: " . money($due) . "\n\n" . how_to_pay_text($due, $cycle);
    }
    // {first_name} is filled in for each person in the household by email_household().
    return "Hi {first_name},\n\n"
        . "Hummingbird has confirmed our $month order, your total and order summary are below.\n\n"
        . (trim($note) !== '' ? trim($note) . "\n\n" : '')
        . (pickup_when($cycle) !== '' ? "Pickup starts " . pickup_when($cycle) . "\n\n" : '')
        . $money
        . "\nYour order:\n\n"
        . order_text($h['summary'], "$month Total", 'Share items', true) . "\n"
        . "You can see it any time at " . config('base_url') . "/?a=order\n";
}

/**
 * The "Order placed" step: emails every household with anything on the month's order its
 * confirmed total, how to pay, the pickup note and the organizer's note, and records when.
 * The emails are queued, so they go out a few a minute. Returns how many households.
 */
function order_placed_send(array $cycle, string $note): int
{
    $households = month_report($cycle)['households'];
    foreach ($households as $h) {
        $due = $h['summary']['due_cents'];
        $subject = "Hummingbird order placed for {$cycle['label']}"
            . ($due > 0 && $h['paid_at'] === null ? ': ' . money($due) . ' due' : '');
        email_household((int) $h['id'], $subject, order_placed_text($cycle, $h, $note), true);
    }
    q('UPDATE cycles SET placed_at = ?, placed_note = ? WHERE id = ?', [now_utc(), trim($note) ?: null, $cycle['id']]);
    return count($households);
}

/** How many people a list of households (from month_report) has to email. */
function household_email_count(array $households): int
{
    $count = 0;
    foreach ($households as $h) {
        $count += count(household_email_recipients((int) $h['id']));
    }
    return $count;
}
