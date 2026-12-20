<?php
declare(strict_types=1);

/**
 * Targeted console notice for the 2026-12-20 backup-exposure incident.
 *
 * The affected audience is an operator-configured JSON campaign in the settings table, so account
 * e-mails/IDs never enter the public repository.  It is deliberately rendered only inside /account/
 * after sign-in and is not dismissible: the red box stays at the top of every console page until
 * the operator switches the campaign off.
 */
const FD_SECURITY_NOTICE_20261220 = 'security_notice_20261220';

/** @return array{user_ids: array<int, bool>}|array{} */
function fd_security_notice_campaign(): array
{
    $raw = trim((string)setting(FD_SECURITY_NOTICE_20261220, ''));
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['enabled'])) {
        return [];
    }
    $ids = [];
    foreach ((array)($data['user_ids'] ?? []) as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $ids[$id] = true;
        }
    }

    return $ids === [] ? [] : ['user_ids' => $ids];
}

function fd_security_notice_for_user(array $user): bool
{
    $campaign = fd_security_notice_campaign();
    $id = (int)($user['id'] ?? 0);

    return $id > 0 && isset($campaign['user_ids'][$id]);
}

/** @return array{title: string, body: string, password: string, ddns: string} */
function fd_security_notice_text(): array
{
    $all = [
        'en' => [
            'title' => 'Security notice: replace your login password and DDNS token',
            'body' => 'A historical backup containing account information was temporarily exposed, and your account e-mail is on the affected list. That backup did not contain password hashes, but as a precaution please change your login password now. If you have ever used dynamic DNS (DDNS), reset your DDNS token too. Changing your password requires confirmation from your registered e-mail.',
            'password' => 'Change login password',
            'ddns' => 'Manage DDNS token',
        ],
        'zh' => [
            'title' => '安全提醒：请立即更换登录密码和 DDNS Token',
            'body' => '一份包含账号信息的历史备份曾短暂处于可下载状态，你的账号邮箱在受影响名单中。该备份不含密码哈希，但为安全起见，请立即更换登录密码；如曾使用动态解析（DDNS），请同时重置 DDNS Token。修改密码需通过注册邮箱确认。',
            'password' => '立即修改登录密码',
            'ddns' => '管理 / 重置 DDNS Token',
        ],
        'zh-hant' => [
            'title' => '安全提醒：請立即更換登入密碼和 DDNS Token',
            'body' => '一份包含帳號資訊的歷史備份曾短暫處於可下載狀態，你的帳號電郵在受影響名單中。該備份不含密碼雜湊，但為安全起見，請立即更換登入密碼；如曾使用動態解析（DDNS），請同時重設 DDNS Token。修改密碼需透過註冊電郵確認。',
            'password' => '立即修改登入密碼',
            'ddns' => '管理 / 重設 DDNS Token',
        ],
        'ja' => [
            'title' => 'セキュリティ警告：ログインパスワードと DDNS トークンを変更してください',
            'body' => 'アカウント情報を含む過去のバックアップファイルが一時的にダウンロード可能な状態でした。あなたのアカウントのメールアドレスが影響対象に含まれています。このバックアップにパスワードハッシュは含まれていませんが、安全のためただちにログインパスワードを変更してください。ダイナミック DNS（DDNS）を利用したことがある場合は、DDNS トークンも再設定してください。パスワードの変更には登録メールアドレスでの確認が必要です。',
            'password' => 'ログインパスワードを変更',
            'ddns' => 'DDNS トークンを管理',
        ],
        'ko' => [
            'title' => '보안 안내: 로그인 비밀번호와 DDNS 토큰을 변경하세요',
            'body' => '계정 정보가 포함된 과거 백업 파일이 일시적으로 다운로드 가능한 상태였습니다. 귀하의 계정 이메일이 영향 대상에 포함되어 있습니다. 해당 백업에는 비밀번호 해시가 없었지만 안전을 위해 지금 바로 로그인 비밀번호를 변경하세요. 동적 DNS(DDNS)를 사용한 적이 있다면 DDNS 토큰도 재설정하세요. 비밀번호 변경은 등록된 이메일 확인이 필요합니다.',
            'password' => '로그인 비밀번호 변경',
            'ddns' => 'DDNS 토큰 관리',
        ],
        'ms' => [
            'title' => 'Notis keselamatan: tukar kata laluan log masuk dan token DDNS anda',
            'body' => 'Fail sandaran lama yang mengandungi maklumat akaun pernah boleh dimuat turun buat sementara waktu, dan e-mel akaun anda tersenarai sebagai terjejas. Fail itu tidak mengandungi cincangan kata laluan, tetapi demi keselamatan sila tukar kata laluan log masuk sekarang. Jika anda pernah menggunakan DNS dinamik (DDNS), tetapkan semula token DDNS anda juga. Menukar kata laluan memerlukan pengesahan melalui e-mel berdaftar.',
            'password' => 'Tukar kata laluan log masuk',
            'ddns' => 'Urus token DDNS',
        ],
    ];
    $lang = function_exists('lang') ? (string)lang() : 'en';

    return $all[$lang] ?? $all['en'];
}

function fd_security_rotation_notice_html(array $user): string
{
    if (!fd_security_notice_for_user($user)) {
        return '';
    }
    $text = fd_security_notice_text();
    $passwordUrl = h(url('account/password.php'));
    $ddnsUrl = h(url('account/ddns.php'));

    return '<div class="fd-security-rotation-notice" data-security-notice="20261220" role="alert"'
        . ' style="margin:0 0 18px;padding:16px 18px;border:2px solid #b42318;border-left:7px solid #b42318;'
        . 'border-radius:10px;background:#fff1f0;color:#7a1b12;box-shadow:0 4px 14px rgba(180,35,24,.16);line-height:1.65">'
        . '<div style="display:flex;align-items:flex-start;gap:9px;font-size:1.08em;font-weight:800;margin-bottom:7px">'
        . '<span aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;flex:0 0 22px;height:22px;'
        . 'margin-top:1px;border-radius:50%;background:#b42318;color:#fff;font-size:15px;font-weight:900">!</span>'
        . '<span>' . h($text['title']) . '</span></div>'
        . '<p style="margin:0 0 11px">' . h($text['body']) . '</p>'
        . '<div style="display:flex;flex-wrap:wrap;gap:9px">'
        . '<a class="btn btn-primary" href="' . $passwordUrl . '" style="display:inline-block;padding:9px 15px;border:1px solid #b42318;'
        . 'border-radius:8px;background:#b42318;color:#fff;font-weight:700;text-decoration:none">'
        . h($text['password']) . '</a>'
        . '<a class="btn btn-outline" href="' . $ddnsUrl . '" style="display:inline-block;padding:9px 15px;border:1px solid #b42318;'
        . 'border-radius:8px;background:#fff;color:#b42318;font-weight:700;text-decoration:none">'
        . h($text['ddns']) . '</a>'
        . '</div></div>' . "\n";
}
