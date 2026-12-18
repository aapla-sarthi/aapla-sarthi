<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/email_templates_lib.php';
$me = require_admin();

/*
 * Email Templates and notification settings (brief section 14).
 * The Admin can change the subject and text of each email, or switch it off.
 * Saved in website_settings; see includes/email_templates_lib.php.
 */
$event = isset(EMAIL_TEMPLATES[get('event')]) ? get('event') : '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($event === '') {
        flash('error', 'Email not found.');
        redirect('emails.php');
    }
    $label = EMAIL_TEMPLATES[$event][0];
    $key = email_template_key($event);
    $old = email_template_load($pdo, $event);

    if (post('action') === 'reset') {
        $pdo->prepare('DELETE FROM website_settings WHERE setting_key = ?')->execute([$key]);
        if ($old['edited']) {
            admin_audit($pdo, 'reset_email_template', 'website_settings', $key, $label);
        }
        flash('success', "{$label}: standard text restored.");
        redirect('emails.php?event=' . $event);
    }

    $new = [
        'enabled' => isset(EMAIL_ALWAYS_ON[$event]) || isset($_POST['enabled']),
        'subject' => trim(preg_replace('/\s+/u', ' ', post('subject'))),
        'body'    => trim(str_replace("\r\n", "\n", post('body'))),
    ];
    if ($new['subject'] === '' || mb_strlen($new['subject']) > 200) $errors[] = 'Subject is required, up to 200 characters.';
    if ($new['body'] === '' || mb_strlen($new['body']) > 5000) $errors[] = 'Text is required, up to 5000 characters.';
    foreach (email_template_unknown($event, $new['subject'] . ' ' . $new['body']) as $name) {
        $errors[] = "{{$name}} is not available in this email. Use only the details listed below.";
    }
    $must = EMAIL_ALWAYS_ON[$event] ?? null;
    if ($must && !str_contains($new['body'], '{' . $must . '}')) {
        $errors[] = "The text must include {{$must}}, or people cannot use this email.";
    }

    if (!$errors) {
        $row = fn(array $t) => ['s' => $t['enabled'] ? 'Yes' : 'No', 'subject' => $t['subject'], 'body' => $t['body']];
        [$before, $after] = changed_fields($row($old), $row($new), ['s' => 'Send this email', 'subject' => 'Subject', 'body' => 'Text']);
        if (!$after) {
            flash('info', 'No changes to save.');
        } else {
            $pdo->prepare("INSERT INTO website_settings (setting_key, setting_value, setting_group, value_type, is_public, updated_by)
                           VALUES (?, ?, 'email_templates', 'json', 0, ?)
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)")
                ->execute([$key, json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $me['id']]);
            admin_audit($pdo, 'update_email_template', 'website_settings', $key, $label, $before, $after);
            flash('success', "{$label}: saved.");
        }
        redirect('emails.php?event=' . $event);
    }
}

$active = 'emails';

// ------------------------------------------------------------ edit one email
if ($event !== '') {
    [$label, $to, $details] = EMAIL_TEMPLATES[$event];
    $t = $errors ? $new + ['edited' => $old['edited']] : email_template_load($pdo, $event);
    $pageTitle = 'Email: ' . $label;
    require __DIR__ . '/includes/layout_top.php';
    ?>
    <p><a href="emails.php">← All emails</a></p>
    <?php if ($errors): ?>
      <div class="alert alert-error" role="alert"><?php foreach ($errors as $er): ?><div><?= e($er) ?></div><?php endforeach; ?></div>
    <?php endif; ?>
    <section class="card">
      <form method="post"><?= csrf_field() ?>
        <p class="hint">Sent to: <b><?= e($to) ?></b></p>
        <?php if (isset(EMAIL_ALWAYS_ON[$event])): ?>
          <p class="hint">This email is always on, because people need it to get back into their account.</p>
        <?php else: ?>
          <label class="check"><input type="checkbox" name="enabled" value="1" <?= $t['enabled'] ? 'checked' : '' ?>> Send this email</label>
        <?php endif; ?>
        <label for="subject">Subject <span class="req">*</span></label>
        <input id="subject" name="subject" type="text" maxlength="200" required value="<?= e($t['subject']) ?>">
        <label for="body">Text <span class="req">*</span></label>
        <textarea id="body" name="body" rows="14" maxlength="5000" required><?= e($t['body']) ?></textarea>
        <p class="hint">Details you can use. Each one is filled in when the email is sent:
          <?php foreach ([...$details, 'site_name'] as $d): ?><code>{<?= e($d) ?>}</code> <?php endforeach; ?></p>
        <button class="btn btn-primary" type="submit" style="margin-top:.6rem">Save</button>
      </form>
      <?php if ($t['edited']): ?>
        <form method="post" data-confirm="Replace your text with the standard text?" style="margin-top:.75rem"><?= csrf_field() ?>
          <input type="hidden" name="action" value="reset">
          <button class="btn btn-sm btn-light" type="submit">Restore standard text</button>
        </form>
      <?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/includes/layout_bottom.php';
    exit;
}

// ------------------------------------------------------------ list
$pageTitle = 'Email Templates';
require __DIR__ . '/includes/layout_top.php';
?>
<p class="hint">Change the text of each email, or switch it off. The addresses that receive admin emails are in <a href="settings.php#email">Website Settings</a>. View sent and failed emails in <a href="email_logs.php">Email Delivery Logs</a>.</p>
<div class="table-wrap">
  <table class="stack">
    <thead><tr><th>Email</th><th>Sent to</th><th>Subject</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach (EMAIL_TEMPLATES as $ev => [$label, $to]): $t = email_template_load($pdo, $ev); ?>
      <tr>
        <td data-label="Email"><b><?= e($label) ?></b></td>
        <td data-label="Sent to"><?= e($to) ?></td>
        <td data-label="Subject"><?= e($t['subject']) ?><?php if ($t['edited']): ?><span class="sub">Edited</span><?php endif; ?></td>
        <td data-label="Status"><span class="badge badge-<?= $t['enabled'] ? 'active' : 'inactive' ?>"><?= $t['enabled'] ? 'On' : 'Off' ?></span></td>
        <td data-label=""><a class="btn btn-sm btn-light" href="emails.php?event=<?= e($ev) ?>">Edit</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php require __DIR__ . '/includes/layout_bottom.php';
