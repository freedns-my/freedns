<?php
declare(strict_types=1);

/**
 * freedns.my - every name in this account, the page the vc.ci screenshots call "My domains".
 *
 * One table: the name, its state, how many records it carries, when it was registered, and a Manage
 * button. The counters above it say how many names and records there are, and the strip under the table
 * repeats the two rules holders ask about (what happens to a refused name, how to hand one over).
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();

$user = require_user();
$zh   = function_exists('lang') && is_zh();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if ((string)($_POST['action'] ?? '') === 'renew') {
        $target = user_domain($user, (int)($_POST['id'] ?? 0));
        if ($target === null) {
            flash($zh ? '找不到这个域名。' : 'That domain was not found.', 'error');
        } elseif (!domain_is_renewable($target)) {
            flash($zh ? '当前域名已永久，无需手动续期。' : 'This name is permanent; no manual renewal is needed.', 'info');
        } else {
            $fdRenewGate = domain_renewal_gate($target);
            if (empty($fdRenewGate['ok']) && $fdRenewGate['reason'] === 'cooldown') {
                flash($zh
                    ? '每 ' . (int)renewal_interval_days() . ' 天只能手动续期一次；下次可续期：' . $fdRenewGate['next_at'] . '。'
                    : 'Manual renewal is limited to once every ' . (int)renewal_interval_days() . ' days; next possible: ' . $fdRenewGate['next_at'] . '.',
                    'info');
            } else {
                $renewed = renew_domain($target);
                flash(!empty($renewed['ok'])
                    ? ($zh ? '续期成功，新的到期日：' . $renewed['expires_at']
                        : 'Renewed. New expiry: ' . $renewed['expires_at'])
                    : ($zh ? '续期失败，请稍后再试。' : 'Renewal failed; try again later.'),
                    !empty($renewed['ok']) ? 'ok' : 'error');
            }
        }
        redirect(url('account/domains.php'));
    }
}

$domains = user_domains($user);

$records = 0;
$active  = 0;
$pending = 0;
foreach ($domains as $domain) {
    $records += (int)($domain['record_count'] ?? 0);
    if ((string)$domain['status'] === 'active') {
        $active++;
    }
    if ((string)$domain['status'] === 'pending') {
        $pending++;
    }
}

$pillClass = static function (string $status): string {
    return match ($status) {
        'active'    => 'vc-pill-ok',
        'pending'   => 'vc-pill-warn',
        'rejected'  => 'vc-pill-err',
        default     => 'vc-pill-muted',
    };
};

page_header($zh ? '我的域名' : 'My domains');
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($zh ? '我的域名' : 'My domains') ?></h1>
    <p class="sub">
      <?= count($domains) ?> <?= h($zh ? '个域名' : 'domain(s)') ?>
      &middot; <?= $records ?> <?= h($zh ? '条记录' : 'record(s)') ?>
      <?php if ($pending > 0): ?>
        &middot; <span class="vc-pill vc-pill-warn"><?= $pending ?> <?= h($zh ? '审核中' : 'pending') ?></span>
      <?php endif; ?>
    </p>
  </div>
  <a class="btn" href="<?= h(url('account/new-domain.php')) ?>"><?= h($zh ? '+ 新域名' : '+ New domain') ?></a>
</div>

<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($zh ? '全部域名' : 'All names') ?></h2>
    <span class="small"><?= $active ?> <?= h($zh ? '个生效' : 'active') ?></span>
  </div>

  <?php if ($domains === []): ?>
  <div class="vc-card-body">
    <div class="vc-empty">
      <strong><?= h($zh ? '还没有域名' : 'No domains yet') ?></strong>
      <p><?= h($zh ? '选一个后缀，填个名字，几秒钟就能用。' : 'Pick a suffix, choose a name, and it is live in seconds.') ?></p>
      <p><a class="btn btn-sm" href="<?= h(url('account/new-domain.php')) ?>"><?= h($zh ? '领一个' : 'Get one') ?></a></p>
    </div>
  </div>
  <?php else: ?>
  <table>
    <tr>
      <th><?= h($zh ? '域名' : 'Domain') ?></th>
      <th><?= h($zh ? '状态' : 'Status') ?></th>
      <th><?= h($zh ? '记录' : 'Records') ?></th>
      <th><?= h($zh ? '注册时间' : 'Registered') ?></th>
      <th><?= h($zh ? '最近更改' : 'Updated') ?></th>
      <th><?= h($zh ? '续期' : 'Renews') ?></th>
      <th></th>
    </tr>
    <?php foreach ($domains as $domain): ?>
    <?php $status = (string)$domain['status']; ?>
    <?php $fdRenewGate = domain_renewal_gate($domain); ?>
    <tr>
      <td>
        <strong><?= h((string)$domain['name']) ?></strong>
        <?php if (!empty($domain['reserved'])): ?>
          <span class="vc-pill vc-pill-muted"><?= h($zh ? '保留' : 'reserved') ?></span>
        <?php endif; ?>
      </td>
      <td><span class="vc-pill <?= $pillClass($status) ?>"><?= h(status_text($status)) ?></span></td>
      <td><?= (int)$domain['record_count'] ?></td>
      <td class="small"><?= h(format_date((string)($domain['created_at'] ?? ''))) ?></td>
      <td class="small">
        <?php if ((int)$domain['change_count'] > 0): ?>
          <span class="vc-pill vc-pill-warn"><?= (int)$domain['change_count'] ?></span>
        <?php else: ?>
          <?= h(format_date((string)($domain['updated_at'] ?? $domain['created_at'] ?? ''))) ?>
        <?php endif; ?>
      </td>
      <td class="small">
        <?= h(function_exists('renewal_state_text') ? renewal_state_text($domain, $zh) : '') ?>
        <?php if (in_array($status, ['active', 'suspended'], true)): ?>
        <form method="post" action="<?= h(url('account/domains.php')) ?>" style="display:inline;margin-left:6px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="renew">
          <input type="hidden" name="id" value="<?= (int)$domain['id'] ?>">
          <button class="btn btn-outline btn-sm" type="submit"><?= h($zh ? '续期' : 'Renew') ?></button>
        </form>
        <?php if ($fdRenewGate['ok'] === false && $fdRenewGate['reason'] === 'cooldown'): ?>
          <div class="small"><?= h($zh ? '下次可续期：' : 'Next possible: ') ?><?= h((string)$fdRenewGate['next_at']) ?></div>
        <?php endif; ?>
        <?php endif; ?>
      </td>
      <td class="actions">
        <?php if (in_array($status, ['active', 'pending'], true) && setting_bool('self_service', true)): ?>
          <a class="btn btn-outline btn-sm" href="<?= h(url('account/manage.php?id=' . (int)$domain['id'])) ?>">
            <?= h($zh ? '管理' : 'Manage') ?></a>
          <?php if ($status === 'active' && function_exists('domain_delete_enabled') && domain_delete_enabled()): ?>
          <a class="btn btn-outline btn-sm" style="color:#b91c1c;border-color:#fecaca"
             href="<?= h(url('account/manage.php?id=' . (int)$domain['id'] . '#delete-domain')) ?>">
            <?= h($zh ? '删除' : 'Delete') ?></a>
          <?php endif; ?>
        <?php else: ?>
          <a class="btn btn-outline btn-sm" href="<?= h(url('status.php')) ?>">
            <?= h($zh ? '查看状态' : 'Status') ?></a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <div class="vc-card-body">
    <p class="vc-note">
      <span><?= h($zh
          ? '被服务商拒绝的域名会留在列表里，说明原因；被删除的域名会释放回池子，别人可以再次申请。'
          : 'A name the provider refuses stays listed with the reason; a deleted name returns to the pool and '
            . 'can be requested again.') ?></span>
      <span><?= h($zh
          ? '2026-12-06 以前注册的账号：域名永久有效。之后的账号：每个域名 ' . (int)renewal_days() . ' 天续期一次，每 ' . (int)renewal_interval_days() . ' 天可手动续期一次，续期免费；到期未续会先停止解析，' . (int)renewal_grace_days() . ' 天宽限期后删除。'
          : 'Accounts created before 2026-12-06 keep permanent names. Later accounts renew every name '
            . 'every ' . (int)renewal_days() . ' days, free of charge; an unrenewed name stops resolving and is deleted after a '
            . (int)renewal_grace_days() . '-day grace period.') ?></span>
    </p>
  </div>
  <?php endif; ?>
</div>
<?php
page_footer();
