<?php
/**
 * Fundraiser Campaign Tracker — lets the Treasurer record offline
 * (check/Zelle/cash) gifts toward a named donation campaign so the public
 * progress bar on the matching fundraiser page (e.g. fundraiser.html) can
 * show online + offline combined. Online totals here are read-only —
 * they come straight from paypal_donations, the same table
 * donate-create-order.php/donate-capture-order.php already maintain.
 *
 * Gated by require_finance() (not require_member_admin()) specifically so
 * the treasurer role — who actually records these offline gifts — can
 * reach this page; admin/settings.php's guard excludes that role.
 */
require_once __DIR__ . '/auth.php';
require_finance();
$pdo = get_pdo();

// Same edit-restriction as income.php: everyone who can view finances can
// see the numbers, but only the Treasurer/super-admin can change the
// hand-entered offline figure.
$can_edit = is_treasurer() || is_super_admin();

// DB-backed instead of the old hardcoded DONATION_CAMPAIGNS constant — lets
// the Treasurer start next year's drive (see the "Start a New Campaign"
// form below) without a code deploy. $active_slug is whichever one
// fundraiser.html actually shows to the public right now; the campaign
// being *viewed/edited* on this page ($campaign) can be a different one if
// the Treasurer picks an older campaign from the switcher.
$campaigns   = donation_campaigns($pdo);
$active_slug = active_campaign_slug($pdo);
$campaign    = trim($_GET['campaign'] ?? '');
if (!isset($campaigns[$campaign])) {
    $campaign = $active_slug ?? array_key_first($campaigns) ?? '';
}

$offline_key       = "fundraiser_{$campaign}_offline_raised";
$year_key          = "fundraiser_{$campaign}_year";
$deadline_key      = "fundraiser_{$campaign}_deadline";
$cadet_count_key   = "fundraiser_{$campaign}_cadet_count";
$show_homepage_key = "fundraiser_{$campaign}_show_homepage";
$all_keys          = $campaign !== '' ? [$offline_key, $year_key, $deadline_key, $cadet_count_key, $show_homepage_key] : [];

$post_action = trim($_POST['action'] ?? 'save');

// Saber Inscriptions section (bottom of the page) — open/close the public
// saber-inscription.html form for this campaign, and edit any cadet's
// inscription. Each is a plain form POST that redirects back, so every
// submit renders a fresh CSRF token.
$can_edit_inscriptions = can_manage_saber_inscriptions();
$can_view_inscriptions = can_view_saber_inscriptions(); // rest of the board: read-only
$inscriptions_open_key = "fundraiser_{$campaign}_inscriptions_open";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit_inscriptions && $campaign !== '' && $post_action === 'inscriptions_toggle') {
    csrf_verify();
    $open = ($_POST['open'] ?? '') === '1' ? '1' : '0';
    $pdo->prepare("INSERT INTO site_settings (setting_key,setting_label,setting_value,setting_type) VALUES (?,'Saber inscriptions open',?,'number') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
        ->execute([$inscriptions_open_key, $open]);
    flash('success', $open === '1' ? 'Saber inscriptions are open — families can submit at saber-inscription.html.' : 'Saber inscriptions are closed — families can no longer change them.');
    header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit_inscriptions && $campaign !== '' && $post_action === 'inscription_save') {
    csrf_verify();
    $member_id = (int)($_POST['member_id'] ?? 0);
    $ystmt = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?');
    $ystmt->execute([$year_key]);
    $roster_year = trim((string)$ystmt->fetchColumn());
    $text = clean_saber_inscription((string)($_POST['inscription'] ?? ''));
    if (saber_year_position((string)($_POST['position'] ?? 'after')) !== 'none') $text = saber_strip_year($text, $roster_year);
    $mstmt = $pdo->prepare('SELECT class_year FROM members WHERE id = ? AND archived = 0');
    $mstmt->execute([$member_id]);
    $member_year = $mstmt->fetchColumn();

    if ($roster_year === '' || $member_year === false || trim((string)$member_year) !== $roster_year) {
        flash('error', "That cadet isn't in this campaign's class year.");
    } elseif ($text === '') {
        // Leaves an opt-out alone — Save on an empty, opted-out row shouldn't
        // silently undo it (that's what Undo Opt-Out is for).
        $pdo->prepare('DELETE FROM saber_inscriptions WHERE campaign_slug = ? AND member_id = ?' . (saber_has_opt_out($pdo) ? ' AND opted_out = 0' : ''))->execute([$campaign, $member_id]);
        flash('success', 'Inscription removed.');
    } elseif ($err = saber_inscription_error($text)) {
        flash('error', h($err));
    } else {
        save_saber_inscription($pdo, $campaign, $member_id, $text, null, (string)($_SESSION['user_name'] ?? 'Officer'), (string)($_POST['position'] ?? 'after'));
        flash('success', 'Inscription saved.');
    }
    header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
}

// Officer marks (or undoes) a family's opt-out — for families who call or
// email instead of using the public page. Undo deletes the row, back to
// "not submitted".
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit_inscriptions && $campaign !== '' && $post_action === 'inscription_optout') {
    csrf_verify();
    $member_id = (int)($_POST['member_id'] ?? 0);
    $ystmt = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?');
    $ystmt->execute([$year_key]);
    $roster_year = trim((string)$ystmt->fetchColumn());
    $mstmt = $pdo->prepare('SELECT class_year FROM members WHERE id = ? AND archived = 0');
    $mstmt->execute([$member_id]);
    $member_year = $mstmt->fetchColumn();
    if (!saber_has_opt_out($pdo)) {
        flash('error', 'Opt-outs are not set up yet — run migrate_saber_opt_out.sql in phpMyAdmin first.');
    } elseif ($roster_year === '' || $member_year === false || trim((string)$member_year) !== $roster_year) {
        flash('error', "That cadet isn't in this campaign's class year.");
    } elseif (($_POST['opted_out'] ?? '') === '1') {
        save_saber_opt_out($pdo, $campaign, $member_id, null, (string)($_SESSION['user_name'] ?? 'Officer'));
        flash('success', 'Marked as opted out — this cadet is left off the saber order.');
    } else {
        $pdo->prepare('DELETE FROM saber_inscriptions WHERE campaign_slug = ? AND member_id = ? AND opted_out = 1')->execute([$campaign, $member_id]);
        flash('success', 'Opt-out removed.');
    }
    header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
}

$inscriptions_deadline_key = "fundraiser_{$campaign}_inscriptions_deadline";
$inscriptions_printed_key  = "fundraiser_{$campaign}_inscriptions_printed_at";
$inscriptions_reminded_key = "fundraiser_{$campaign}_inscriptions_reminded_at";

// Mark/unmark a cadet as actually receiving a saber — the order PDF lists
// only awarded cadets once any are marked.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit_inscriptions && $campaign !== '' && $post_action === 'inscription_award') {
    csrf_verify();
    $member_id = (int)($_POST['member_id'] ?? 0);
    $ystmt = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?');
    $ystmt->execute([$year_key]);
    $roster_year = trim((string)$ystmt->fetchColumn());
    $mstmt = $pdo->prepare('SELECT class_year FROM members WHERE id = ? AND archived = 0');
    $mstmt->execute([$member_id]);
    $member_year = $mstmt->fetchColumn();
    if (!saber_awards_available($pdo)) {
        flash('error', 'Saber awards are not set up yet — run migrate_saber_awards.sql in phpMyAdmin first.');
    } elseif ($roster_year === '' || $member_year === false || trim((string)$member_year) !== $roster_year) {
        flash('error', "That cadet isn't in this campaign's class year.");
    } else {
        $awarded = ($_POST['awarded'] ?? '') === '1';
        set_saber_award($pdo, $campaign, $member_id, $awarded, (string)($_SESSION['user_name'] ?? 'Officer'));
        flash('success', $awarded ? 'Marked as receiving a saber.' : 'Removed from the saber list.');
    }
    header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
}

// Optional last day families can submit/change (inclusive). Blank clears it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit_inscriptions && $campaign !== '' && $post_action === 'inscriptions_deadline') {
    csrf_verify();
    $raw = trim((string)($_POST['deadline'] ?? ''));
    $deadline = saber_valid_date($raw);
    if ($raw !== '' && $deadline === '') {
        flash('error', 'Please pick a valid date.');
    } else {
        saber_save_setting($pdo, $inscriptions_deadline_key, 'Saber inscriptions deadline', $deadline);
        flash('success', $deadline === '' ? 'Inscription deadline cleared.' : 'Inscriptions will close automatically after ' . saber_deadline_label($deadline) . '.');
    }
    header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
}

// Email every family who hasn't submitted (only awarded cadets' families
// once any cadet is marked Awarded). One email per address, parents only.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit_inscriptions && $campaign !== '' && $post_action === 'inscriptions_remind') {
    csrf_verify();
    $c = saber_inscription_campaign($pdo);
    if (!$c || $c['slug'] !== $campaign || !$c['open']) {
        flash('error', "Reminders can only go out while this campaign's inscriptions are open — otherwise the link would just say they're closed.");
        header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
    }
    $roster = saber_inscription_roster($pdo, $campaign, $c['year']) ?? [];
    $any_awarded = (bool)array_filter($roster, fn($r) => (int)$r['awarded'] === 1);
    require_once __DIR__ . '/mailer.php';
    $sent = 0; $failed = 0; $families = 0;
    foreach ($roster as $r) {
        if ((string)($r['inscription'] ?? '') !== '') continue;
        if ((int)$r['opted_out'] === 1) continue; // already answered: no saber
        if ($any_awarded && (int)$r['awarded'] !== 1) continue;
        $to = array_unique(array_filter(array_map('strtolower', array_map('trim', [(string)$r['parent1_email'], (string)$r['parent2_email']])),
            fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        if (!$to) continue;
        $families++;
        $cadet = cadet_full_name($r);
        $body = CLUB_NAME . "\n"
              . "Saber Inscription Needed\n"
              . str_repeat('─', 48) . "\n\n"
              . "We don't have a saber inscription on file yet for Cadet {$cadet} (Class of {$c['year']}).\n\n"
              . "Please enter the name to be engraved here — you'll verify with your cadet's\n"
              . "last name, birthday, and this email address (no login needed):\n"
              . SITE_URL . "saber-inscription.html\n\n"
              . ($c['deadline'] !== '' ? 'Inscriptions close ' . saber_deadline_label($c['deadline']) . ".\n\n" : '')
              . "Questions? Contact treasurer@alabamafalcons.org.\n\n"
              . str_repeat('─', 48) . "\n" . CLUB_NAME . "\n" . SITE_URL;
        foreach ($to as $addr) {
            send_notification($addr, "Saber inscription needed: Cadet {$cadet}", $body) ? $sent++ : $failed++;
        }
    }
    if ($families > 0) {
        saber_save_setting($pdo, $inscriptions_reminded_key, 'Saber inscriptions last reminder', date('Y-m-d H:i:s') . '|' . $families);
    }
    flash($failed ? 'error' : 'success', $families === 0
        ? 'Nobody to remind — every ' . ($any_awarded ? 'awarded ' : '') . 'family with an email on file has submitted.'
        : "Reminder sent to {$families} " . ($families === 1 ? 'family' : 'families') . " ({$sent} email" . ($sent === 1 ? '' : 's') . ')'
          . ($failed ? "; {$failed} could not be sent." : '.'));
    header('Location: fundraiser.php?campaign=' . urlencode($campaign) . '#inscriptions'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit && $post_action === 'activate') {
    csrf_verify();
    $target = trim($_POST['campaign'] ?? '');
    if (!isset($campaigns[$target])) {
        flash('error', 'Unknown campaign.');
    } else {
        activate_donation_campaign($pdo, $target);
        flash('success', h($campaigns[$target]) . ' is now the active campaign — fundraiser.html will show it.');
    }
    header('Location: fundraiser.php?campaign=' . urlencode($target)); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit && $post_action === 'create') {
    csrf_verify();
    $new_slug_raw  = trim($_POST['new_slug'] ?? '');
    $new_label_raw = trim($_POST['new_label'] ?? '');
    $new_year_raw  = trim($_POST['new_year'] ?? '');
    $new_deadline_raw = trim($_POST['new_deadline'] ?? '');
    $new_cadet_count_raw = trim($_POST['new_cadet_count'] ?? '');
    $new_show_homepage   = isset($_POST['new_show_homepage']);

    $errors = [];
    if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $new_slug_raw)) $errors[] = 'Campaign ID must be lowercase letters, numbers, and hyphens only (e.g. saber-fund-2028).';
    elseif (isset($campaigns[$new_slug_raw]))                     $errors[] = 'That campaign ID already exists — pick a different one.';
    if ($new_label_raw === '')                                     $errors[] = 'Campaign name cannot be blank.';
    if ($new_year_raw === '')                                      $errors[] = 'Target class year cannot be blank.';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $new_deadline_raw))   $errors[] = 'Deadline must be a valid date.';
    if (!ctype_digit($new_cadet_count_raw) || (int)$new_cadet_count_raw < 1) $errors[] = 'Number of cadets must be a whole number of at least 1.';

    if ($errors) {
        flash('error', implode(' ', $errors));
        header('Location: fundraiser.php?campaign=' . urlencode($campaign)); exit;
    }

    create_donation_campaign($pdo, $new_slug_raw, $new_label_raw, $new_year_raw, $new_deadline_raw, (int)$new_cadet_count_raw, $new_show_homepage);
    flash('success', 'Started "' . h($new_label_raw) . '" and made it active — fundraiser.html now shows this campaign.');
    header('Location: fundraiser.php?campaign=' . urlencode($new_slug_raw)); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit && $post_action === 'save') {
    csrf_verify();
    $offline_raw     = trim($_POST['offline_raised'] ?? '');
    $year_raw        = trim($_POST['year'] ?? '');
    $deadline_raw    = trim($_POST['deadline'] ?? '');
    $cadet_count_raw = trim($_POST['cadet_count'] ?? '');
    $show_homepage   = isset($_POST['show_homepage']);

    $errors = [];
    if (!is_numeric($offline_raw) || (float)$offline_raw < 0)     $errors[] = 'Offline total must be a number of $0 or more.';
    if ($year_raw === '')                                          $errors[] = 'Target class year cannot be blank.';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline_raw))       $errors[] = 'Deadline must be a valid date.';
    if (!ctype_digit($cadet_count_raw) || (int)$cadet_count_raw < 1) $errors[] = 'Number of cadets must be a whole number of at least 1.';

    if ($errors) {
        flash('error', implode(' ', $errors));
        header('Location: fundraiser.php?campaign=' . urlencode($campaign)); exit;
    }

    $updates = [
        $offline_key       => number_format((float)$offline_raw, 2, '.', ''),
        $year_key          => mb_substr($year_raw, 0, 20),
        $deadline_key      => $deadline_raw,
        $cadet_count_key   => $cadet_count_raw,
        $show_homepage_key => $show_homepage ? '1' : '0',
    ];

    // Check which rows actually exist via SELECT first, rather than
    // inferring existence from UPDATE's affected-row count — PDO's MySQL
    // driver reports 0 affected rows whenever the new value is identical to
    // what's already stored (not just when the row is missing), which was
    // flagging an unchanged field as "missing" on every re-save.
    $keys = array_keys($updates);
    $stmt = $pdo->prepare('SELECT setting_key FROM site_settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
    $stmt->execute($keys);
    $found = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $missing = array_diff($keys, $found);

    if ($missing) {
        flash('error', 'Some settings could not be saved — has the saber-fund migration been fully run? Missing: ' . h(implode(', ', $missing)));
    } else {
        $stmt = $pdo->prepare('UPDATE site_settings SET setting_value = ? WHERE setting_key = ?');
        foreach ($updates as $key => $val) $stmt->execute([$val, $key]);
        flash('success', 'Campaign settings updated.');
    }
    header('Location: fundraiser.php?campaign=' . urlencode($campaign)); exit;
}

$vals = [];
if ($all_keys) {
    $stmt = $pdo->prepare('SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN (' . implode(',', array_fill(0, count($all_keys), '?')) . ')');
    $stmt->execute($all_keys);
    foreach ($stmt->fetchAll() as $r) $vals[$r['setting_key']] = $r['setting_value'];
}
$offline       = (float)($vals[$offline_key] ?? 0);
$year          = $vals[$year_key] ?? '';
$deadline      = $vals[$deadline_key] ?? '';
$show_homepage = ($vals[$show_homepage_key] ?? '1') !== '0';
[$cadet_count, $goal] = $campaign !== '' ? campaign_cadet_count_and_goal($pdo, $campaign) : [0, 0.0];
// FYI only — no longer drives the goal (see campaign_cadet_count_and_goal()
// in admin/lib.php): the fund now targets the whole class, with paid
// members just prioritized, so this is shown purely for reference.
$live_paid_cadet_count = $campaign !== '' ? campaign_paid_cadet_count($pdo, $year) : 0;
$settings_missing = $campaign !== '' && count($vals) < count($all_keys);
$campaign_label = $campaign !== '' ? saber_fund_label($pdo, $campaign, $campaigns[$campaign]) : '';

$raised_online = 0.0;
$recent = [];
if ($campaign !== '') {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM paypal_donations WHERE campaign = ? AND status = 'captured'");
    $stmt->execute([$campaign]);
    $raised_online = (float)$stmt->fetchColumn();

    // Same column fallbacks as the PDF — see campaign_donations() in lib.php.
    $recent = campaign_donations($pdo, $campaign, 25);
}

// Grouped by honoree for handing each cadet a list of who gave in their
// honor — separate from $recent above (which is capped at 25 and sorted by
// date, the wrong shape for "everything for cadet X"). Always shows the
// donor's real name here regardless of their public show-name preference:
// that preference only controls the public donor wall on fundraiser.html,
// not this internal, treasurer-only list.
$by_honoree = [];
if ($campaign !== '') {
    try {
        $stmt = $pdo->prepare(
            "SELECT honoree_last_name, donor_name, donor_email, amount, captured_at
             FROM paypal_donations
             WHERE campaign = ? AND status = 'captured' AND honoree_last_name IS NOT NULL AND honoree_last_name <> ''
             ORDER BY honoree_last_name ASC, captured_at ASC"
        );
        $stmt->execute([$campaign]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $by_honoree[$row['honoree_last_name']][] = $row;
        }
    } catch (\PDOException $e) {
        // honoree_last_name column doesn't exist yet — no honoree section, not an error.
    }
}

$inscription_roster = null;
$inscriptions_open  = false; // the officer's Open/Closed switch
$inscriptions_deadline = '';
$inscriptions_printed_at = '';
$inscriptions_reminded = '';
if ($can_view_inscriptions && $campaign !== '') {
    $inscription_roster = saber_inscription_roster($pdo, $campaign, $year);
    $ostmt = $pdo->prepare('SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN (?, ?, ?, ?)');
    $ostmt->execute([$inscriptions_open_key, $inscriptions_deadline_key, $inscriptions_printed_key, $inscriptions_reminded_key]);
    $ivals = $ostmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $inscriptions_open       = (string)($ivals[$inscriptions_open_key] ?? '') === '1';
    $inscriptions_deadline   = saber_valid_date((string)($ivals[$inscriptions_deadline_key] ?? ''));
    $inscriptions_printed_at = (string)($ivals[$inscriptions_printed_key] ?? '');
    $inscriptions_reminded   = (string)($ivals[$inscriptions_reminded_key] ?? '');
}

$raised_total = $raised_online + $offline;
$pct = $goal > 0 ? min(100, round($raised_total / $goal * 100)) : 0;

// Suggests the next slug/label/year for "Start a New Campaign" based on the
// currently *active* campaign's year (not whichever one is being viewed
// above) — next year's cadets follow from whichever drive is actually
// running now, regardless of what the Treasurer happens to be looking at.
$suggest_year = (int)date('Y') + 1;
if ($active_slug) {
    $active_year_val = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ?');
    $active_year_val->execute(["fundraiser_{$active_slug}_year"]);
    $active_year = (int)$active_year_val->fetchColumn();
    if ($active_year > 0) $suggest_year = $active_year + 1;
}
$suggest_slug = 'saber-fund-' . $suggest_year;
if (isset($campaigns[$suggest_slug])) $suggest_slug = ''; // already exists — Treasurer picks their own instead of a colliding default

admin_header($campaign_label !== '' ? 'Fundraiser: ' . $campaign_label : 'Fundraiser Campaigns');
echo show_flash();
?>

<div class="page-head">
  <h1>🗡️ <?= $campaign_label !== '' ? h($campaign_label) : 'Fundraiser Campaigns' ?></h1>
  <a href="dashboard.php" class="btn btn-secondary">← Dashboard</a>
</div>

<?php if ($campaigns): ?>
<form method="GET" class="card" style="max-width:640px;display:flex;gap:.75rem;align-items:flex-end;flex-wrap:wrap">
  <div class="form-group" style="margin:0;flex:1;min-width:220px">
    <label style="font-size:.72rem">Viewing Campaign</label>
    <select name="campaign" onchange="this.form.submit()">
      <?php foreach ($campaigns as $slug => $label): ?>
      <option value="<?= h($slug) ?>" <?= $slug===$campaign?'selected':'' ?>><?= h($label) ?><?= $slug===$active_slug?' (active)':'' ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php if ($can_edit && $campaign !== $active_slug): ?>
  <noscript><button type="submit" class="btn btn-secondary btn-sm">Switch</button></noscript>
  <?php endif; ?>
</form>
<?php if ($can_edit && $campaign !== '' && $campaign !== $active_slug): ?>
<form method="POST" style="margin:0 0 1.5rem">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="activate">
  <input type="hidden" name="campaign" value="<?= h($campaign) ?>">
  <button type="submit" class="btn btn-secondary btn-sm" onclick="return confirm('Make this the campaign fundraiser.html shows to the public?')">Make This Campaign Active</button>
</form>
<?php endif; ?>
<?php endif; ?>

<?php if ($settings_missing): ?>
<div class="alert alert-error">
  Missing one or more <code>site_settings</code> rows for this campaign. Run <code>migrate_saber_fund.sql</code> and
  <code>migrate_saber_fund_year.sql</code> in phpMyAdmin, then reload this page.
</div>
<?php endif; ?>

<?php if ($campaign !== ''): ?>
<div class="card" style="max-width:640px">
  <h2 style="margin-bottom:1rem">Progress</h2>
  <div style="font-size:2rem;font-weight:700;color:#002554;margin-bottom:.25rem">
    $<?= number_format($raised_total, 2) ?> <span style="font-size:1rem;font-weight:400;color:#5a6a7a">of $<?= number_format($goal, 2) ?> goal</span>
  </div>
  <div style="background:#e1e5eb;border-radius:99px;height:14px;overflow:hidden;margin-bottom:1rem">
    <div style="height:100%;width:<?= $pct ?>%;background:#A6192E;border-radius:99px"></div>
  </div>
  <div style="display:flex;gap:2rem;font-size:.85rem;color:#5a6a7a;margin-bottom:1.5rem">
    <div><strong style="color:#003594;font-size:1.1rem;display:block">$<?= number_format($raised_online, 2) ?></strong>Online (PayPal, live)</div>
    <div><strong style="color:#003594;font-size:1.1rem;display:block">$<?= number_format($offline, 2) ?></strong>Offline (checks/Zelle/cash)</div>
    <div><strong style="color:#003594;font-size:1.1rem;display:block"><?= $pct ?>%</strong>Funded</div>
  </div>
  <div style="background:#f7f9fc;border-radius:6px;padding:.85rem 1rem;margin-bottom:1.5rem;font-size:.85rem;color:#5a6a7a">
    <strong style="color:#003594"><?= $cadet_count ?> cadet<?= $cadet_count === 1 ? '' : 's' ?></strong> in the Class of <?= h($year ?: '—') ?> &times; $<?= number_format(SABER_PRICE, 0) ?>/saber = <strong style="color:#003594">$<?= number_format($goal, 2) ?> goal</strong>
    <br>Set below — the whole class, not just paid members. FYI: <strong><?= $live_paid_cadet_count ?></strong> paid member<?= $live_paid_cadet_count === 1 ? '' : 's' ?> currently ha<?= $live_paid_cadet_count === 1 ? 's' : 've' ?> a cadet in this class year.
  </div>

  <?php if ($can_edit): ?>
  <form method="POST">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="form-row col-2">
      <div class="form-group">
        <label>Offline Total Raised ($)</label>
        <input type="number" step="0.01" min="0" name="offline_raised" value="<?= h(number_format($offline, 2, '.', '')) ?>">
      </div>
      <div class="form-group">
        <label>Target Class Year</label>
        <input type="text" name="year" value="<?= h($year) ?>" placeholder="2027">
        <p style="font-size:.72rem;color:#9aa5b4;margin:.35rem 0 0">Must match cadets' Graduation Year on file exactly — used for the "in honor of a specific cadet" donor list, which is still limited to paid members.</p>
      </div>
    </div>
    <div class="form-row col-2">
      <div class="form-group">
        <label>Number of Cadets</label>
        <input type="number" min="1" step="1" name="cadet_count" value="<?= h((string)$cadet_count) ?>">
        <p style="font-size:.72rem;color:#9aa5b4;margin:.35rem 0 0">The whole graduating class this fund is trying to cover — not just paid members. Goal is recalculated from this number.</p>
      </div>
      <div class="form-group">
        <label>Deadline</label>
        <input type="date" name="deadline" value="<?= h($deadline) ?>">
      </div>
    </div>
    <p style="font-size:.72rem;color:#9aa5b4;margin:-.5rem 0 1rem">Update "Offline Total Raised" whenever a check, Zelle, or cash gift comes in — enter the new running total, not just the latest gift. These feed the public fundraiser page's headline, story text, and countdown automatically. The browser-tab title and social-share preview text are separate and still static — those would need a one-off edit to fully match.</p>
    <div class="form-group" style="display:flex;align-items:center;gap:.5rem">
      <input type="checkbox" name="show_homepage" id="fr_show_homepage" value="1" style="width:auto" <?= $show_homepage?'checked':'' ?>>
      <label for="fr_show_homepage" style="font-weight:400;text-transform:none;cursor:pointer;margin:0;font-size:.9rem">Show progress on the homepage (index.html hero)</label>
    </div>
    <button type="submit" class="btn btn-primary">Save Campaign Settings</button>
  </form>
  <?php else: ?>
  <p style="font-size:.82rem;color:#9aa5b4">Only the Treasurer or an admin can update campaign settings.</p>
  <?php endif; ?>
</div>

<div class="card" style="max-width:1100px">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1rem">
    <h2 style="margin:0">Recent Online Donations</h2>
    <?php if (!empty($recent)): ?>
    <a class="btn btn-primary btn-sm" href="donations-pdf.php?campaign=<?= urlencode($campaign) ?>">Download PDF (All Donations)</a>
    <?php endif; ?>
  </div>
  <?php if (empty($recent)): ?>
    <p style="color:#9aa5b4;font-size:.85rem">No online donations captured for this campaign yet.</p>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table>
    <thead><tr><th>Date</th><th>Donor</th><th>Email</th><th>Amount</th><th>Public?</th><th>In Honor Of</th><th>Comment</th></tr></thead>
    <tbody>
      <?php foreach ($recent as $r): ?>
      <tr>
        <td style="white-space:nowrap"><?= h(date('M j, Y', strtotime($r['captured_at']))) ?></td>
        <td><?= h($r['donor_name'] ?: '—') ?></td>
        <td><?= !empty($r['donor_email']) ? '<a href="mailto:' . h($r['donor_email']) . '">' . h($r['donor_email']) . '</a>' : '—' ?></td>
        <td style="white-space:nowrap">$<?= number_format($r['amount'], 2) ?></td>
        <td><?= !array_key_exists('show_name', $r) ? '—' : ((int)$r['show_name'] === 0 ? 'Anonymous' : 'Shown') ?></td>
        <td><?= h($r['honoree_last_name'] ?? '') ?: '—' ?></td>
        <td style="min-width:200px"><?= h($r['donor_comment'] ?? '') ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<div class="card" style="max-width:640px">
  <h2 style="margin-bottom:.25rem">Donations by Cadet</h2>
  <p style="font-size:.82rem;color:#9aa5b4;margin-bottom:1rem">Every gift given "in honor of" a specific cadet, grouped for handing that cadet their own list of who gave toward their saber. Real donor names are always shown here regardless of a donor's public "anonymous" choice — that setting only affects the public donor wall on the fundraiser page.</p>
  <?php if (empty($by_honoree)): ?>
    <p style="color:#9aa5b4;font-size:.85rem">No donations have been designated for a specific cadet yet.</p>
  <?php else: ?>
    <?php foreach ($by_honoree as $last_name => $gifts): ?>
    <?php $subtotal = array_sum(array_column($gifts, 'amount')); ?>
    <div style="margin-bottom:1.5rem">
      <h3 style="font-size:.95rem;color:#003594;margin-bottom:.5rem">Cadet <?= h($last_name) ?> — <span style="color:#1b5e20">$<?= number_format($subtotal, 2) ?> total</span></h3>
      <table>
        <thead><tr><th>Date</th><th>Donor</th><th>Amount</th></tr></thead>
        <tbody>
          <?php foreach ($gifts as $g): ?>
          <tr>
            <td><?= h(date('M j, Y', strtotime($g['captured_at']))) ?></td>
            <td><?= h($g['donor_name'] ?: $g['donor_email']) ?></td>
            <td>$<?= number_format($g['amount'], 2) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<?php if ($can_view_inscriptions): ?>
<div class="card" style="max-width:900px" id="inscriptions">
  <h2 style="margin-bottom:.25rem">🗡️ Saber Inscriptions</h2>
  <?php if ($inscription_roster === null): ?>
    <div class="alert alert-error" style="margin-top:1rem">The <code>saber_inscriptions</code> table doesn't exist yet. Run <code>migrate_saber_inscriptions.sql</code> in phpMyAdmin, then reload this page.</div>
  <?php else: ?>
    <?php
      $with_text = count(array_filter($inscription_roster, fn($r) => (string)($r['inscription'] ?? '') !== ''));
      $is_active = $campaign === $active_slug;
      $public_url = 'https://alabamafalcons.org/saber-inscription.html';
      $has_awards = saber_awards_available($pdo);
      $awarded_rows = array_filter($inscription_roster, fn($r) => (int)$r['awarded'] === 1);
      $awarded_count = count($awarded_rows);
      $awarded_with_text = count(array_filter($awarded_rows, fn($r) => (string)($r['inscription'] ?? '') !== ''));
      $deadline_passed = saber_deadline_passed($inscriptions_deadline);
      $effectively_open = $inscriptions_open && !$deadline_passed;
      // Who a reminder would go to right now (same rule as the handler).
      $has_opt_out = saber_has_opt_out($pdo);
      $opted_out_count = count(array_filter($inscription_roster, fn($r) => (int)$r['opted_out'] === 1));
      $remind_count = count(array_filter($inscription_roster, fn($r) =>
          (string)($r['inscription'] ?? '') === '' && (int)$r['opted_out'] !== 1 && ($awarded_count === 0 || (int)$r['awarded'] === 1)
          && (filter_var(trim((string)$r['parent1_email']), FILTER_VALIDATE_EMAIL) || filter_var(trim((string)$r['parent2_email']), FILTER_VALIDATE_EMAIL))));
      $show_formats = count(saber_year_formats()) > 1;
      [$reminded_at, $reminded_n] = array_pad(explode('|', $inscriptions_reminded, 2), 2, '');
    ?>
    <p style="font-size:.82rem;color:#9aa5b4;margin-bottom:1rem">
      Families of Class of <?= h($year ?: '—') ?> cadets enter what goes on the saber at
      <a href="<?= h($public_url) ?>" target="_blank" rel="noopener"><?= h($public_url) ?></a>, verifying with cadet last name + birthday + email on file (no login).
      They type the name only and pick how the class year is added: &ldquo;Name <?= h($year ?: '2027') ?>&rdquo; or &ldquo;Name &ndash; Class of <?= h($year ?: '2027') ?>&rdquo;. They can change it until you close inscriptions or the deadline passes. Edit any entry below, including for families who email or call instead. Clearing the box and saving removes it.
      <br><strong>Awarded</strong> = this cadet is actually getting a saber (paid members first, then the lottery). Once anyone is marked Awarded, the PDFs list only awarded cadets.
      <br><strong>Opted out</strong> = the family said their cadet doesn't need a saber. They're skipped by reminders and left off the PDFs (listed separately at the bottom of the list PDF).
    </p>
    <?php if (!$can_edit_inscriptions): ?>
      <div class="alert" style="background:#eef3fb;border:1px solid #c9d6ea;color:#002554;font-size:.85rem">View only — the Treasurer or Admin makes changes here.</div>
    <?php endif; ?>
    <?php if (!$has_opt_out): ?>
      <div class="alert alert-error">The opt-out choice needs <code>migrate_saber_opt_out.sql</code> run in phpMyAdmin. Until then, families only see the inscription box.</div>
    <?php endif; ?>
    <?php if (!$is_active): ?>
      <div class="alert alert-error">This isn't the active campaign, so the public page isn't collecting for it. Its list is shown for reference.</div>
    <?php endif; ?>
    <?php if (!$has_awards): ?>
      <div class="alert alert-error">The Awarded column needs <code>migrate_saber_awards.sql</code> run in phpMyAdmin. Until then, the PDFs list every cadet who submitted.</div>
    <?php endif; ?>

    <div style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;margin-bottom:.75rem">
      <span style="font-size:.9rem">
        <strong style="color:<?= $effectively_open ? '#1b5e20' : '#A6192E' ?>"><?= $effectively_open ? 'Open' : ($inscriptions_open && $deadline_passed ? 'Closed (deadline passed)' : 'Closed') ?></strong>
        &middot; <strong><?= $with_text ?></strong> of <?= count($inscription_roster) ?> submitted
        <?php if ($opted_out_count): ?>&middot; <strong><?= $opted_out_count ?></strong> opted out<?php endif; ?>
        <?php if ($awarded_count): ?>&middot; <strong><?= $awarded_with_text ?></strong> of <?= $awarded_count ?> awarded submitted<?php endif; ?>
      </span>
      <?php if ($can_edit_inscriptions): ?>
      <form method="POST" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="inscriptions_toggle">
        <input type="hidden" name="open" value="<?= $inscriptions_open ? '0' : '1' ?>">
        <button type="submit" class="btn btn-secondary btn-sm" onclick="return confirm('<?= $inscriptions_open ? 'Close inscriptions? Families will no longer be able to change theirs.' : 'Open inscriptions so families can submit and edit them?' ?>')"><?= $inscriptions_open ? 'Close Inscriptions' : 'Open Inscriptions' ?></button>
      </form>
      <?php endif; ?>
      <button type="button" class="btn btn-secondary btn-sm" onclick="navigator.clipboard.writeText('<?= h($public_url) ?>').then(()=>{this.textContent='Link Copied ✓'})">Copy Link for Families</button>
      <a class="btn btn-primary btn-sm" href="saber-inscriptions-pdf.php?campaign=<?= urlencode($campaign) ?>">Download PDF (List)</a>
      <a class="btn btn-secondary btn-sm" href="saber-inscriptions-pdf.php?campaign=<?= urlencode($campaign) ?>&amp;layout=slips">PDF (One Page per Cadet)</a>
    </div>

    <div style="display:flex;gap:1.25rem;align-items:flex-end;flex-wrap:wrap;margin-bottom:1.25rem;font-size:.85rem">
      <?php if (!$can_edit_inscriptions): ?>
      <span>Deadline: <strong><?= $inscriptions_deadline !== '' ? h(date('M j, Y', strtotime($inscriptions_deadline))) : 'none set' ?></strong></span>
      <?php else: ?>
      <form method="POST" style="display:flex;gap:.4rem;align-items:flex-end;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="inscriptions_deadline">
        <label style="margin:0">Deadline <span style="font-weight:400;color:#9aa5b4">(last day, closes automatically after)</span>
          <input type="date" name="deadline" value="<?= h($inscriptions_deadline) ?>" style="width:auto;display:block;margin-top:.2rem">
        </label>
        <button type="submit" class="btn btn-secondary btn-sm">Save Deadline</button>
      </form>
      <form method="POST" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="inscriptions_remind">
        <button type="submit" class="btn btn-secondary btn-sm" <?= ($effectively_open && $is_active && $remind_count) ? '' : 'disabled' ?>
          onclick="return confirm('Email a reminder to <?= (int)$remind_count ?> <?= $remind_count === 1 ? 'family' : 'families' ?> who <?= $awarded_count ? 'are awarded a saber but ' : '' ?>haven\'t submitted?')">
          Remind <?= (int)$remind_count ?> <?= $awarded_count ? 'Awarded ' : '' ?><?= $remind_count === 1 ? 'Family' : 'Families' ?> Without One
        </button>
      </form>
      <?php endif; ?>
      <span style="color:#9aa5b4">
        <?php if ($reminded_at !== ''): ?>Last reminder: <?= h(date('M j, g:i a', strtotime($reminded_at))) ?> (<?= (int)$reminded_n ?> families).<?php endif; ?>
        <?php if ($inscriptions_printed_at !== ''): ?> Last PDF: <?= h(date('M j, g:i a', strtotime($inscriptions_printed_at))) ?>.<?php endif; ?>
      </span>
    </div>

    <?php if (!$inscription_roster): ?>
      <p style="color:#9aa5b4;font-size:.85rem">No active members have a cadet in the Class of <?= h($year ?: '—') ?>. Check the Target Class Year above matches cadets' Graduation Year on file.</p>
    <?php else: ?>
    <table>
      <thead><tr><th>Cadet</th><?php if ($has_awards): ?><th>Awarded</th><?php endif; ?><th>Inscription</th><th>Last Updated</th></tr></thead>
      <tbody>
        <?php foreach ($inscription_roster as $r):
          $r_text = (string)($r['inscription'] ?? '');
          $r_awarded = (int)$r['awarded'] === 1;
          $r_opted_out = (int)$r['opted_out'] === 1;
          $name_mismatch = $r_text !== '' && !saber_inscription_has_last_name($r_text, $r);
          $changed_since_print = $r_text !== '' && $inscriptions_printed_at !== '' && !empty($r['updated_at']) && strtotime($r['updated_at']) > strtotime($inscriptions_printed_at);
        ?>
        <tr<?= $r_opted_out ? ' style="background:#f1f3f5;color:#6b7785"' : ($r_awarded ? ' style="background:#fffbea"' : '') ?>>
          <td>
            <?= h(cadet_full_name($r)) ?>
            <?php if ((int)$r['membership_paid'] === 1): ?><span style="font-size:.7rem;background:#e8f5e9;color:#1b5e20;border-radius:99px;padding:.1rem .45rem;margin-left:.3rem">Paid</span><?php endif; ?>
            <?php if ($r_opted_out): ?><div style="margin-top:.25rem"><span style="font-size:.72rem;background:#37474f;color:#fff;border-radius:99px;padding:.12rem .5rem;font-weight:700" title="<?= h('Opted out ' . (!empty($r['updated_at']) ? date('M j, Y', strtotime($r['updated_at'])) : '') . ' by ' . (string)($r['updated_by'] ?? '')) ?>">🚫 Opted out — no saber</span></div><?php endif; ?>
          </td>
          <?php if ($has_awards): ?>
          <td>
            <?php if (!$can_edit_inscriptions): ?>
              <?= $r_awarded ? '<strong style="color:#003594">✓ Awarded</strong>' : '<span style="color:#9aa5b4">—</span>' ?>
            <?php else: ?>
            <form method="POST" style="margin:0">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="inscription_award">
              <input type="hidden" name="member_id" value="<?= (int)$r['id'] ?>">
              <input type="hidden" name="awarded" value="<?= $r_awarded ? '0' : '1' ?>">
              <button type="submit" class="btn btn-sm <?= $r_awarded ? 'btn-primary' : 'btn-secondary' ?>" title="<?= $r_awarded ? 'Click to remove from the saber list' : 'Click to mark as receiving a saber' ?>"><?= $r_awarded ? '✓ Awarded' : 'Award' ?></button>
            </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
          <td>
            <?php if (!$can_edit_inscriptions): ?>
              <?php if ($r_text !== ''): ?>
                <strong><?= h(saber_engraving($r_text, $year, $r['year_position'] ?? 'after')) ?></strong>
              <?php elseif (!$r_opted_out): ?>
                <span style="color:#9aa5b4">Not submitted</span>
              <?php endif; ?>
              <?php if ($r_opted_out && $r_awarded): ?>
                <div style="font-size:.75rem;color:#A6192E;margin-top:.2rem">⚠ Marked Awarded but the family opted out.</div>
              <?php endif; ?>
            <?php else: ?>
            <form method="POST" style="display:flex;gap:.4rem;margin:0">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="inscription_save">
              <input type="hidden" name="member_id" value="<?= (int)$r['id'] ?>">
              <?php if ($show_formats): $r_pos = saber_year_position($r['year_position'] ?? 'after'); ?>
              <select name="position" title="How the class year is engraved" style="width:auto;font-weight:600">
                <?php foreach (saber_year_formats() as $fk => $fmt): ?>
                  <option value="<?= h($fk) ?>" <?= $r_pos === $fk ? 'selected' : '' ?>><?= h($fk === 'none' ? 'Name only (no year)' : strtr($fmt, ['{N}' => 'Name', '{Y}' => $year])) ?></option>
                <?php endforeach; ?>
              </select>
              <?php endif; ?>
              <input type="text" name="inscription" value="<?= h($r_text) ?>" maxlength="<?= SABER_INSCRIPTION_MAX ?>" placeholder="<?= $r_opted_out ? 'Opted out — no saber' : 'Not submitted' ?>" style="flex:1;min-width:180px;font-weight:600">
              <?php if (!$show_formats): ?><span style="align-self:center;font-weight:600;color:#5a6a7a;white-space:nowrap">- Class of <?= h($year) ?></span><?php endif; ?>
              <button type="submit" class="btn btn-secondary btn-sm">Save</button>
            </form>
            <?php if ($has_opt_out && ($r_opted_out || $r_text === '')): ?>
              <form method="POST" style="margin:.3rem 0 0;display:flex;gap:.5rem;align-items:center;font-size:.78rem">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="inscription_optout">
                <input type="hidden" name="member_id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="opted_out" value="<?= $r_opted_out ? '0' : '1' ?>">
                <?php if ($r_opted_out): ?><span style="background:#eceff1;color:#37474f;border-radius:99px;padding:.1rem .5rem;font-weight:600">Opted out</span><?php endif; ?>
                <button type="submit" class="btn btn-secondary btn-sm" style="padding:.15rem .5rem;font-size:.75rem"
                  onclick="return confirm('<?= $r_opted_out ? 'Remove the opt-out? This cadet goes back to Not submitted.' : 'Mark this cadet as opted out (no saber)?' ?>')"><?= $r_opted_out ? 'Undo Opt-Out' : 'Mark Opted Out' ?></button>
              </form>
              <?php if ($r_opted_out && $r_awarded): ?>
                <div style="font-size:.75rem;color:#A6192E;margin-top:.2rem">⚠ Marked Awarded but the family opted out. Remove the award so the saber can go to another cadet.</div>
              <?php endif; ?>
            <?php endif; ?>
            <?php endif; /* can_edit_inscriptions */ ?>
            <?php if ($name_mismatch): ?>
              <div style="font-size:.75rem;color:#A6192E;margin-top:.2rem">⚠ Doesn't contain the last name on file (&ldquo;<?= h((string)$r['cadet_last_name']) ?>&rdquo;) — check spelling.</div>
            <?php endif; ?>
            <?php if ($changed_since_print): ?>
              <div style="font-size:.75rem;color:#8a5a00;margin-top:.2rem">↻ Changed after the last PDF was downloaded — re-download before ordering.</div>
            <?php endif; ?>
          </td>
          <td style="font-size:.8rem;color:#5a6a7a;white-space:nowrap">
            <?php if (!empty($r['updated_at'])): ?>
              <?= h(date('M j, Y', strtotime($r['updated_at']))) ?><br><?= h((string)($r['updated_by'] ?? '')) ?>
            <?php else: ?>—<?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($can_edit): ?>
<div class="card" style="max-width:640px">
  <h2 style="margin-bottom:.25rem">Start a New Campaign</h2>
  <p style="font-size:.82rem;color:#9aa5b4;margin-bottom:1rem">Use this once a year, when a new class's cadets need sabers — it creates a fresh campaign and makes it the one <code>fundraiser.html</code> shows publicly. The campaign you're currently viewing above stays untouched, for the treasurer's own records.</p>
  <form method="POST">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <div class="form-row col-2">
      <div class="form-group">
        <label>Campaign ID</label>
        <input type="text" name="new_slug" value="<?= h($suggest_slug) ?>" placeholder="saber-fund-2028" pattern="[a-z0-9]+(-[a-z0-9]+)*">
        <p style="font-size:.72rem;color:#9aa5b4;margin:.35rem 0 0">Lowercase letters, numbers, and hyphens only — used internally to tag donations, never shown to donors.</p>
      </div>
      <div class="form-group">
        <label>Campaign Name</label>
        <input type="text" name="new_label" value="Class of <?= h($suggest_year) ?> Saber Fund" placeholder="Class of 2028 Saber Fund">
      </div>
    </div>
    <div class="form-row col-2">
      <div class="form-group">
        <label>Target Class Year</label>
        <input type="text" name="new_year" value="<?= h($suggest_year) ?>" placeholder="2028">
        <p style="font-size:.72rem;color:#9aa5b4;margin:.35rem 0 0">Must match cadets' Graduation Year on file exactly.</p>
      </div>
      <div class="form-group">
        <label>Number of Cadets</label>
        <input type="number" min="1" step="1" name="new_cadet_count" placeholder="20">
        <p style="font-size:.72rem;color:#9aa5b4;margin:.35rem 0 0">The whole graduating class this fund is trying to cover — not just paid members.</p>
      </div>
    </div>
    <div class="form-row col-2">
      <div class="form-group">
        <label>Deadline</label>
        <input type="date" name="new_deadline">
      </div>
    </div>
    <div class="form-group" style="display:flex;align-items:center;gap:.5rem">
      <input type="checkbox" name="new_show_homepage" id="fr_new_show_homepage" value="1" style="width:auto" checked>
      <label for="fr_new_show_homepage" style="font-weight:400;text-transform:none;cursor:pointer;margin:0;font-size:.9rem">Show progress on the homepage (index.html hero)</label>
    </div>
    <button type="submit" class="btn btn-primary" onclick="return confirm('Start this new campaign and make it the one fundraiser.html shows publicly?')">Start Campaign &amp; Make It Active</button>
  </form>
</div>
<?php endif; ?>

<?php admin_footer(); ?>
