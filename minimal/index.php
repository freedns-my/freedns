<?php
declare(strict_types=1);

/**
 * freedns.my - 极简UI (Minimal UI): home page.
 *
 * Restored from the withdrawn EU.org-style pages. The layout follows the old registry style (one large
 * title, rules between sections, a short bulleted list of pointers). The words here are the registry's
 * own: nothing is quoted from another site.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/minimal.php';

fd_start_session();
$user = minimal_user();

minimal_head('极简UI — FreeDNS, free domain names');
minimal_bar($user);
?>
<h1>FreeDNS, free domain names</h1>

<blockquote>
  A domain name is an address. Anybody who publishes something - a page, a server, an archive - should be
  able to have one of their own, without paying a yearly fee for the privilege.
</blockquote>

<hr class="thick">

<p>
  FreeDNS gives out second-level names under a small set of suffixes, free of charge, to individuals and
  small projects: a personal page, a home server, a handful of records.
</p>

<p>
  Names are handed out from an account. One invitation code creates that account; from then on the account
  requests names itself, and a name is live the moment it is registered. A name with no records at all is
  perfectly fine - records can be added later, or never.
</p>

<p>
  The registry is run by one operator, without advertising and without fees. What it asks in return is
  ordinary behaviour: no spam, no fraud, no names registered to squat on a word and sell it on.
</p>

<hr class="thick">

<p><b>Sign-in or sign-up <a href="<?= h(minimal_url('login.php')) ?>">here</a>!</b></p>

<?php if ($user === null): ?>
<h2>Sign in</h2>
<form method="post" action="<?= h(minimal_url('login.php')) ?>">
  <?= csrf_field() ?>
  <table>
    <tr><td>E-mail or user name</td><td><input type="text" name="login" size="26" maxlength="190" autocomplete="username" required></td></tr>
    <tr><td>Password</td><td><input type="password" name="password" size="26" maxlength="200" autocomplete="current-password" required></td></tr>
    <tr><td></td><td><input type="submit" value="Sign in"></td></tr>
  </table>
</form>
<p class="small">No account yet? <a href="<?= h(url('account/register.php')) ?>">Create one with an invitation code</a>.</p>
<?php else: ?>
<h2>Menu</h2>
<ul>
  <li><a href="<?= h(minimal_url('account.php')) ?>">My names</a> - the names in this account and their records;</li>
  <li><a href="<?= h(url('account/new-domain.php')) ?>">Request a name</a> - add another name to this account;</li>
  <li><a href="<?= h(url('account/theme.php')) ?>">Interface</a> - switch between Modern UI, Minimal UI and Classic;</li>
  <li><a href="<?= h(minimal_url('account.php?do=logout')) ?>">Sign out</a>.</li>
</ul>
<?php endif; ?>

<h2>What you can read</h2>
<ul>
  <li>the <a href="<?= h(url('legal.php')) ?>">rules</a> that apply to every name here;</li>
  <li>the <a href="<?= h(url('domains.php')) ?>">suffixes</a> currently open for registration;</li>
  <li>how to <a href="<?= h(url('account/register.php')) ?>">get an account and request a name</a>;</li>
  <li>how to <a href="<?= h(url('abuse.php')) ?>">report a name</a> that breaks those rules.</li>
</ul>
<?php
minimal_foot();
