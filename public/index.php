<?php
// Every request comes through here. The "a" value in the address picks the page.
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/auth.php';
require dirname(__DIR__) . '/src/catalog.php';
require dirname(__DIR__) . '/src/orders.php';
require dirname(__DIR__) . '/src/shares.php';
require dirname(__DIR__) . '/src/organizer.php';
require dirname(__DIR__) . '/src/payments.php';
require dirname(__DIR__) . '/src/members.php';
require dirname(__DIR__) . '/src/mailings.php';
require dirname(__DIR__) . '/src/layout.php';
require dirname(__DIR__) . '/src/pages/order.php';
require dirname(__DIR__) . '/src/pages/shares.php';
require dirname(__DIR__) . '/src/pages/organizer.php';
require dirname(__DIR__) . '/src/pages/organizer_people.php';
require dirname(__DIR__) . '/src/pages/unsubscribe.php';
require dirname(__DIR__) . '/src/pages/household.php';

$action = (string) ($_GET['a'] ?? 'home');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$member = current_member();

// ---- Pages that work without being signed in ----

if ($action === 'login') {
    $sent = false;
    if ($isPost) {
        send_login_link((string) ($_POST['email'] ?? ''));
        $sent = true;
    }
    page_start('Sign in');
    ?>
    <div class="card narrow stack">
      <h1>Sign in</h1>
      <?php if ($sent): ?>
        <p class="notice">If that address is on our member list, a sign-in link is on its way. It works for <?= (int) config('login_link_minutes') ?> minutes.</p>
        <p class="note">Nothing after a few minutes? Check your spam folder, or contact Brent.</p>
      <?php else: ?>
        <p class="note">Enter your email and we'll send you a link. There is no password to remember.</p>
        <form method="post" action="/?a=login" class="stack">
          <div>
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required>
          </div>
          <button class="btn" type="submit">Email me a sign-in link</button>
        </form>
      <?php endif; ?>
    </div>
    <?php
    page_end();
    exit;
}

if ($action === 'verify') {
    // The emailed link lands here. Signing in takes one more tap, because some email
    // programs open links automatically to scan them, which would use the link up.
    $token = (string) ($_REQUEST['t'] ?? '');
    if ($isPost && complete_login($token)) {
        redirect('/');
    }
    $good = !$isPost && check_login_token($token) !== null;
    page_start('Sign in');
    ?>
    <div class="card narrow stack">
      <?php if ($good): ?>
        <h1>Welcome back</h1>
        <form method="post" action="/?a=verify" class="stack">
          <input type="hidden" name="t" value="<?= e($token) ?>">
          <button class="btn" type="submit">Sign in to <?= e(config('site_name')) ?></button>
        </form>
      <?php else: ?>
        <h1>That link has expired</h1>
        <p class="note">Sign-in links work once and only for a short time.</p>
        <p><a href="/?a=login">Send me a new link</a></p>
      <?php endif; ?>
    </div>
    <?php
    page_end();
    exit;
}

if ($action === 'unsubscribe') {
    // Reached from the link at the bottom of group emails; no sign-in needed.
    page_unsubscribe($isPost);
    exit;
}

if ($action === 'confirm-email') {
    // Reached from the link sent to a member's new email address; no sign-in needed.
    page_confirm_email($isPost);
    exit;
}

// ---- Everything below needs a signed-in member ----

if (!$member) {
    redirect('/?a=login');
}
if ($isPost) {
    require_csrf();
}

if ($action === 'logout' && $isPost) {
    logout();
    redirect('/?a=login');
}

if ($action === 'order') {
    page_order($member, $isPost);
    exit;
}
if ($action === 'shares') {
    page_shares($member, $isPost);
    exit;
}
if ($action === 'household') {
    page_household($member, $isPost);
    exit;
}
if ($action === 'organizer') {
    // Organizer pages are for members marked is_admin. Everyone else is turned away
    // here, before any organizer code runs.
    if (!$member['is_admin']) {
        http_response_code(403);
        page_start('Organizers only');
        echo '<div class="card narrow stack"><h1>Organizers only</h1>'
            . '<p>This page is for the people who run the order.</p><p><a href="/">Back to home</a></p></div>';
        page_end();
        exit;
    }
    page_organizer($member, $isPost);
    exit;
}

// Home
$cycle = current_cycle();
page_start('Home');
// A closed month this household has not been marked paid for: a reminder until it is.
past_due_notices((int) $member['household_id']);
?>
<div class="card stack">
  <?php if ($cycle && $cycle['status'] === 'open'): ?>
    <h1>Place your <?= e(cycle_month_name($cycle)) ?> order</h1>
  <?php else: ?>
    <h1>Hello, <?= e(first_name($member)) ?></h1>
  <?php endif; ?>
  <?php if (!$cycle): ?>
    <p>No order is open right now. You'll get an email when the next one opens. You can save items for it any time from My order.</p>
  <?php elseif ($cycle['status'] === 'open'): ?>
    <p>Hello, <?= e(first_name($member)) ?>. Orders are due <?= e(fmt_local($cycle['due_at'])) ?>.</p>
  <?php else: ?>
    <p>The <strong><?= e($cycle['label']) ?></strong> order is locked and being placed. Anything you add now is saved for next month.</p>
  <?php endif; ?>
  <p class="row">
    <a class="btn" href="/?a=order">My order</a>
    <a class="btn" href="/?a=shares">Share items</a>
    <a class="btn quiet" href="/?a=household">My household</a>
  </p>
</div>
<?php
page_end();
