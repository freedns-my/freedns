<?php
declare(strict_types=1);

/**
 * freedns.my - 极简UI (Minimal UI): sign-in (nic.eu.org manner).
 *
 * E-mail (or user name) and password only. No GitHub, no NodeLoc, no other identity provider - that is
 * the point of this interface. The second factor, once enabled, is still enforced by the console guard
 * after this first step.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/minimal.php';

fd_start_session();

$errors = [];
$next   = safe_relative_url((string)($_GET['next'] ?? ''), minimal_path('account.php'));

/* Only a page inside the Minimal UI, or the current new-domain form, may be the destination. */
$minimalDir  = rtrim(str_replace('\\', '/', dirname(minimal_path('index.php'))), '/') . '/';
$newDomainPath = (string)(parse_url(url('account/new-domain.php'), PHP_URL_PATH) ?: '/account/new-domain.php');
$nextPath    = (string)(parse_url($next, PHP_URL_PATH) ?? '');
if (!str_starts_with($nextPath, $minimalDir) && $nextPath !== $newDomainPath) {
    $next = minimal_path('account.php');
}

$user = minimal_user();
if ($user !== null) {
    header('Location: ' . $next, true, 302);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $login    = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($login === '' || $password === '') {
        $errors[] = 'Both fields are required.';
    } else {
        $result = user_login($login, $password);
        if (!empty($result['ok'])) {
            header('Location: ' . $next, true, 302);
            exit;
        }
        $errors[] = match ((string)($result['error'] ?? '')) {
            'val.user_pending'   => 'That account has not been confirmed yet. Check the mailbox you registered with.',
            'val.user_suspended' => 'That account is suspended.',
            'val.throttled'      => 'Too many attempts. Please wait a little and try again.',
            'val.user_credentials' => 'Wrong address or password.',
            'val.user_no_table'  => 'The account database is not available yet.',
            default              => 'Could not sign in. Please try again.',
        };
    }
}

minimal_head('Sign in — 极简UI');
minimal_bar($user);
?>
<h2>Sign in</h2>

<?php minimal_messages($errors); ?>

<form method="post" action="<?= h(minimal_url('login.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= h($next) ?>">
  <table>
    <tr><td>E-mail or user name</td><td><input type="text" name="login" size="28" maxlength="190" autocomplete="username" required></td></tr>
    <tr><td>Password</td><td><input type="password" name="password" size="28" maxlength="200" autocomplete="current-password" required></td></tr>
    <tr><td></td><td><input type="submit" value="Sign in"></td></tr>
  </table>
</form>

<p class="small">
  <a href="<?= h(url('account/forgot.php')) ?>">Forgotten password</a> &middot;
  <a href="<?= h(url('account/register.php')) ?>">Create an account</a>
</p>
<p class="small">
  This interface offers e-mail and password only: GitHub and NodeLoc sign-in live on the
  <a href="<?= h(url('account/login.php')) ?>">standard interface</a>.
</p>
<?php
minimal_foot();
