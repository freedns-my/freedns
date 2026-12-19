<?php
declare(strict_types=1);

/**
 * freedns.my - the permanent-quota upgrade.
 *
 * A new account starts with the normal registration quota (10 names by default). The limit is lifted
 * permanently when all three conditions hold:
 *
 *   1. a GitHub account is linked to the console account;
 *   2. a NodeLoc account is linked to the console account;
 *   3. that GitHub account starred the registry repository.
 *
 * The star is verified from the repository's stargazer list, compared with the GitHub id stored on the
 * account, so nobody can claim somebody else's star. The upgrade is triggered by the holder pressing
 * "Verify and upgrade" on account/upgrade.php; it does not change the renewal cycle - names keep their
 * 360-day renewal.
 */

/** The repository whose star unlocks the upgrade. */
function upgrade_repo(): string
{
    $repo = trim((string)setting('upgrade_repo', ''));
    if ($repo === '') {
        $repo = function_exists('star_bonus_repo') ? star_bonus_repo() : '';
    }
    if ($repo === '') {
        $repo = 'freedns-my/freedns';
    }

    return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) === 1 ? $repo : 'freedns-my/freedns';
}

function upgrade_repo_url(): string
{
    return 'https://github.com/' . upgrade_repo();
}

function upgrade_enabled(): bool
{
    return setting_bool('upgrade_enabled', true) && quota_columns_ready();
}

/** Legacy accounts already have no limit; the upgrade page explains that and shows no form. */
function upgrade_is_legacy(array $user): bool
{
    return function_exists('user_policy_permanent') && user_policy_permanent($user);
}

function upgrade_is_done(array $user): bool
{
    return (int)($user['quota_unlimited'] ?? 0) === 1;
}

function upgrade_github_linked(array $user): bool
{
    return trim((string)($user['github_id'] ?? '')) !== '';
}

function upgrade_nodeloc_linked(array $user): bool
{
    return function_exists('nodeloc_columns_ready')
        && nodeloc_columns_ready()
        && trim((string)($user['nodeloc_id'] ?? '')) !== '';
}

/**
 * The three conditions as the page shows them. "starred" is null until the GitHub list is consulted.
 *
 * @return array{github:bool, nodeloc:bool, starred:bool|null, repo:string, repo_url:string,
 *               github_url:string, nodeloc_url:string, link_github:string, link_nodeloc:string}
 */
function upgrade_requirements(array $user, ?bool $starred = null): array
{
    return [
        'github'      => upgrade_github_linked($user),
        'nodeloc'     => upgrade_nodeloc_linked($user),
        'starred'     => $starred,
        'repo'        => upgrade_repo(),
        'repo_url'    => upgrade_repo_url(),
        'github_url'  => url('account/github.php?action=link'),
        'nodeloc_url' => url('account/nodeloc.php?do=link'),
    ];
}

/**
 * Consults the repository stargazers and answers whether the linked GitHub account is among them.
 *
 * @return array{ok:bool, starred:bool, error:string, count:int}
 */
function upgrade_check_star(array $user, bool $force = false): array
{
    if (!upgrade_github_linked($user)) {
        return ['ok' => false, 'starred' => false, 'error' => 'github_not_linked', 'count' => 0];
    }
    if (!function_exists('github_current_user_star')) {
        return ['ok' => false, 'starred' => false, 'error' => 'github_off', 'count' => 0];
    }

    $check = github_current_user_star($user);
    if (!empty($check['ok'])) {
        return ['ok' => true, 'starred' => !empty($check['starred']), 'error' => '', 'count' => 0];
    }

    $error = (string)($check['error'] ?? 'lookup');
    if ($error === 'token_missing') {
        return ['ok' => false, 'starred' => false, 'error' => 'github_relink', 'count' => 0];
    }
    if ($error === 'token_revoked') {
        return ['ok' => false, 'starred' => false, 'error' => 'github_revoked', 'count' => 0];
    }

    return ['ok' => false, 'starred' => false, 'error' => 'star_lookup', 'count' => 0];
}

/**
 * Verifies everything and lifts the quota when all three conditions hold.
 *
 * @return array{ok:bool, error:string, message:string}
 */
function upgrade_attempt(array $user): array
{
    if (!upgrade_enabled()) {
        return ['ok' => false, 'error' => 'upgrade_off', 'message' => ''];
    }
    if (upgrade_is_legacy($user)) {
        return ['ok' => true, 'error' => '', 'message' => 'legacy'];
    }
    if (upgrade_is_done($user)) {
        return ['ok' => true, 'error' => '', 'message' => 'already'];
    }
    if (!upgrade_github_linked($user)) {
        return ['ok' => false, 'error' => 'github_not_linked', 'message' => ''];
    }
    if (!upgrade_nodeloc_linked($user)) {
        return ['ok' => false, 'error' => 'nodeloc_not_linked', 'message' => ''];
    }

    $check = upgrade_check_star($user, true);
    if (empty($check['ok'])) {
        $code = (string)($check['error'] ?? 'star_lookup');
        if (in_array($code, ['github_relink', 'github_revoked', 'github_not_linked'], true)) {
            return ['ok' => false, 'error' => $code, 'message' => ''];
        }

        return ['ok' => false, 'error' => 'star_lookup', 'message' => $code];
    }
    if (empty($check['starred'])) {
        return ['ok' => false, 'error' => 'not_starred', 'message' => upgrade_repo()];
    }

    db_query(
        'UPDATE users SET quota_unlimited = 1, quota_limit = NULL, star_bonus_at = NOW(), star_bonus_repo = ? WHERE id = ?',
        [upgrade_repo(), (int)$user['id']]
    );
    log_action('quota_upgraded', 'user', (int)$user['id'],
        (string)($user['username'] ?? '') . ' unlocked the permanent quota (GitHub starred ' . upgrade_repo() . ')');

    return ['ok' => true, 'error' => '', 'message' => 'upgraded'];
}
