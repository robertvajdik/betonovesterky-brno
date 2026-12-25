<?php
declare(strict_types=1);
/*
 * Kalkulace zakázky – práce, malování, materiál, doprava; tisk / PDF, převod do smlouvy a faktury.
 *   ?list=1          přehled kalkulací
 *   (bez parametrů)  nová kalkulace pro nového zákazníka
 *   ?inquiry=ID      nová kalkulace předvyplněná z poptávky
 *   ?copy=ID         nová kalkulace jako kopie
 *   ?id=ID           hotová kalkulace k tisku
 *   ?id=ID&edit=1    úprava
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/admin-nav.php';
require_once __DIR__ . '/../includes/quote.php';

// PUBLIC_DOC = zobrazení pro zákazníka přes soukromý odkaz (pages/track.php ověřil token): jen čtení
if (!defined('PUBLIC_DOC') && empty($_SESSION['admin_id'])) {
    header('Location: ' . url('admin/'), true, 303);
    exit;
}

$self     = url('admin/quote.php');
$id       = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$inqId    = (int) ($_GET['inquiry'] ?? $_POST['inquiry_id'] ?? 0);
$edit     = isset($_GET['edit']);
$errors   = [];
$vatPayer = prop_bool('inv.vat_payer');

const QUOTE_FIELDS = ['client_name', 'client_address', 'client_phone', 'client_email', 'client_ico', 'client_dic',
                      'place', 'area', 'date', 'valid_until', 'vat_rate', 'discount', 'note'];

function quote_iso(string $v): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}
function quote_date(string $iso): string { return $iso !== '' ? date('j. n. Y', strtotime($iso)) : ''; }

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['action'] ?? '') : '';
if ($action !== '' && !csrf_ok()) {
    $errors[] = t('adm.contract.err_csrf');
} elseif ($action === 'delete') {
    q("DELETE FROM quotes WHERE id = ?", [$id]);
    flash('quote', t('adm.quote.deleted'));
    redirect($self . '?list=1');
} elseif ($action === 'status' && in_array($_POST['status'] ?? '', QUOTE_STATUSES, true)) {
    // ruční změna: datum odpovědi zákazníka už k novému stavu nepatří
    q("UPDATE quotes SET replied_at = IF(status = ?, replied_at, NULL), status = ?, updated_at = NOW() WHERE id = ?", [$_POST['status'], $_POST['status'], $id]);
    // z přehledu zpět do přehledu se stejným filtrem a hledáním
    redirect($self . '?' . (isset($_GET['list']) ? http_build_query(array_intersect_key($_GET, ['list' => 1, 'status' => 1, 'q' => 1])) : 'id=' . $id));
} elseif ($action === 'send' && ($quote = quote_load($id))) {
    // e-mail s odkazem: zákazník kalkulaci zobrazí, vytiskne a přijme bez přihlášení
    $inqRow = $quote['inquiry_id'] ? (q("SELECT id, email, lang, status FROM inquiries WHERE id = ?", [(int) $quote['inquiry_id']])->fetch() ?: null) : null;
    $to = (string) $quote['d']['client_email'] ?: (string) ($inqRow['email'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        flash('quote', t('adm.quote.no_email'));
    } else {
        if (!$inqRow) {
            $inqRow = ['id' => quote_make_inquiry($quote['d']), 'lang' => 'cs', 'status' => 'in_progress'];
            q("UPDATE quotes SET inquiry_id = ? WHERE id = ?", [$inqRow['id'], $id]);
        }
        $lang = in_array($inqRow['lang'], LANGS, true) ? $inqRow['lang'] : 'cs';
        $until = (string) $quote['d']['valid_until'];
        // stav před odesláním: odkaz musí fungovat hned, jak e-mail dorazí
        q("UPDATE quotes SET status = 'sent', replied_at = NULL WHERE id = ?", [$id]);
        $ok = send_customer_mail($to, $lang, 'quote', ['number' => $quote['number'], 'amount' => quote_money((float) $quote['total']),
            'valid' => $until !== '' ? quote_date($until) : '—', 'url' => track_link((int) $inqRow['id'], $lang, '&quote=' . $id)]);
        if ($ok) {
            q("UPDATE quotes SET sent_at = NOW() WHERE id = ?", [$id]);
            if (in_array($inqRow['status'], ['new', 'in_progress'], true)) q("UPDATE inquiries SET status = 'quoted', updated_at = NOW() WHERE id = ?", [(int) $inqRow['id']]);
        } else {
            q("UPDATE quotes SET status = ?, replied_at = ? WHERE id = ?", [$quote['status'], $quote['replied_at'], $id]);
        }
        flash('quote', $ok ? t('adm.quote.sent', ['email' => $to]) : t('adm.quote.send_fail', ['error' => smtp_error() ?: 'mail()']));
    }
    redirect($self . '?id=' . $id);
} elseif ($action === 'save') {
    $d = [];
    foreach (QUOTE_FIELDS as $f) $d[$f] = post($f, $f === 'note' ? 5000 : 300);
    foreach (['date', 'valid_until'] as $f) $d[$f] = quote_iso($d[$f]);
    if ($d['date'] === '') $d['date'] = date('Y-m-d');
    if (!in_array($d['vat_rate'], ['21', '12', '0'], true)) $d['vat_rate'] = '21';
    if (!$vatPayer) $d['vat_rate'] = '0';
    $disc = max(0, min(100, quote_num($d['discount'])));
    $d['discount'] = $disc > 0 ? quote_qty($disc) : '';
    $d['items'] = [];
    foreach ((array) ($_POST['items'] ?? []) as $it) {
        if (!is_array($it)) continue;
        $val   = fn(string $k, int $max) => is_string($it[$k] ?? null) ? mb_substr(trim($it[$k]), 0, $max) : '';
        $qty   = quote_num($val('qty', 20));
        $price = $val('price', 20);
        if ($qty <= 0 || $price === '') continue;              // nevyplněný řádek se nezapočítá
        $d['items'][] = ['kind' => isset(QUOTE_KINDS[$val('kind', 20)]) ? $val('kind', 20) : 'other', 'desc' => $val('desc', 500),
                         'qty' => $qty, 'unit' => $val('unit', 20), 'price' => quote_num($price)];
    }
    if ($d['client_name'] === '') $errors[] = t('adm.quote.err_name');
    if ($d['client_email'] !== '' && !filter_var($d['client_email'], FILTER_VALIDATE_EMAIL)) $errors[] = t('form.err_email');
    if (!$d['items']) $errors[] = t('adm.quote.err_items');

    if (!$errors) {
        $total = quote_doc_totals($d)['total'];
        $json  = json_encode($d, JSON_UNESCAPED_UNICODE);
        if ($id) {
            q("UPDATE quotes SET data = ?, total = ?, status = 'draft', replied_at = NULL, updated_at = NOW() WHERE id = ?", [$json, $total, $id]);
        } else {
            db()->beginTransaction();
            try {
                if (!$inqId && !empty($_POST['make_inquiry'])) {
                    $inqId = quote_make_inquiry($d);           // nový zákazník
                }
                for ($try = 0; ; $try++) {
                    try {
                        q("INSERT INTO quotes (number, inquiry_id, data, total) VALUES (?,?,?,?)", [next_quote_number(), $inqId ?: null, $json, $total]);
                        break;
                    } catch (PDOException $ex) {
                        if ($try >= 3 || (int) ($ex->errorInfo[1] ?? 0) !== 1062) throw $ex;   // souběh → další číslo
                    }
                }
                $id = (int) db()->lastInsertId();
                db()->commit();
            } catch (Throwable $ex) {
                db()->rollBack();
                throw $ex;
            }
        }
        redirect($self . '?id=' . $id);
    }
}

$head = function (string $title): string {
    return '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
         . '<title>' . e($title) . ' | ' . te('adm.title') . '</title>'
         . '<link href="https://fonts.googleapis.com/css2?family=Archivo:wght@700;800&family=Manrope:wght@400;600;700&display=swap" rel="stylesheet">'
         . '<link rel="stylesheet" href="' . e(asset('css/style.css')) . '"><link rel="stylesheet" href="' . e(asset('css/admin.css')) . '"></head>'
         . '<body class="admin">' . admin_menu('quotes') . '<main class="container admin-main">';
};
$deleteForm = fn(array $r): string => '<form method="post" class="inline" action="' . e($self) . '" onsubmit="return confirm('
    . e(json_encode(t('adm.quote.confirm_delete', ['number' => $r['number']]), JSON_UNESCAPED_UNICODE)) . ')">' . csrf_field()
    . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="btn btn--small btn--danger">' . te('adm.delete') . '</button></form>';

// ---------- Přehled ----------
if (isset($_GET['list'])):
    $fq = mb_substr(trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 100);
    $fs = in_array($_GET['status'] ?? '', QUOTE_STATUSES, true) ? $_GET['status'] : '';
    $where = []; $par = [];
    if ($fs !== '') { $where[] = 'status = ?'; $par[] = $fs; }
    if ($fq !== '') { $where[] = '(number LIKE ? OR data LIKE ?)'; $like = '%' . addcslashes($fq, '%_\\') . '%'; array_push($par, $like, $like); }
    $rows  = q("SELECT * FROM quotes" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY id DESC LIMIT 1000", $par)->fetchAll();
    $stats = [];
    foreach (q("SELECT status, COUNT(*) AS n, SUM(total) AS s FROM quotes GROUP BY status")->fetchAll() as $x) $stats[$x['status']] = $x;
    $listUrl = fn(string $st) => $self . '?' . http_build_query(array_filter(['list' => '1', 'status' => $st, 'q' => $fq], fn($v) => $v !== ''));
    echo $head(t('adm.quote.list_title')); ?>
  <h1><?= te('adm.quote.list_title') ?> <a href="<?= e($self) ?>" class="btn btn--small"><?= te('adm.quote.new') ?></a></h1>
  <?php if ($flash = flash('quote')): ?><div class="alert alert--ok" role="status"><?= e($flash) ?></div><?php endif; ?>
  <nav class="subtabs">
    <a href="<?= e($listUrl('')) ?>" class="<?= $fs === '' ? 'is-active' : '' ?>"><?= te('adm.inq.all') ?></a>
    <?php foreach (QUOTE_STATUSES as $st): ?><a href="<?= e($listUrl($st)) ?>" class="<?= $fs === $st ? 'is-active' : '' ?>"><?= te('adm.quote.st_' . $st) ?> (<?= (int) ($stats[$st]['n'] ?? 0) ?>)</a><?php endforeach; ?>
  </nav>
  <form method="get" class="form quote-search" role="search">
    <input type="hidden" name="list" value="1"><?php if ($fs !== ''): ?><input type="hidden" name="status" value="<?= e($fs) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($fq) ?>" placeholder="<?= te('adm.quote.search_ph') ?>" aria-label="<?= te('adm.invoice.search') ?>">
    <button class="btn btn--small"><?= te('adm.invoice.search') ?></button>
  </form>
  <dl class="inv-sum quote-stats">
    <?php foreach (['sent', 'accepted'] as $st): ?><div><dt><?= te('adm.quote.st_' . $st) ?></dt><dd><?= quote_money((float) ($stats[$st]['s'] ?? 0)) ?></dd></div><?php endforeach; ?>
  </dl>
  <?php if (!$rows): ?><p class="muted"><?= te($where ? 'adm.quote.no_match' : 'adm.quote.empty') ?></p><?php else: ?>
  <div class="cards">
    <?php foreach ($rows as $r): $d = (array) json_decode($r['data'], true); ?>
      <article class="item card quote-card">
        <div class="card__top">
          <a href="<?= e($self . '?id=' . $r['id']) ?>"><strong><?= e($r['number']) ?></strong></a>
          <form method="post" class="inline" action="<?= e($listUrl($fs)) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <select name="status" class="status status--q-<?= e($r['status']) ?> quote-status" autocomplete="off" onchange="this.form.submit()" aria-label="<?= te('adm.invoice.x_state') ?> <?= e($r['number']) ?>"><?php foreach (QUOTE_STATUSES as $st): ?><option value="<?= $st ?>"<?= $r['status'] === $st ? ' selected' : '' ?>><?= te('adm.quote.st_' . $st) ?></option><?php endforeach; ?></select></form>
        </div>
        <h2><?= e($d['client_name'] ?? '') ?></h2>
        <?php if (($d['client_address'] ?? '') !== ''): ?><p><?= e($d['client_address']) ?></p><?php endif; ?>
        <p class="muted"><?= te('adm.quote.date') ?>: <?= e(quote_date((string) ($d['date'] ?? ''))) ?><?= $r['status'] === 'sent' && quote_expired($d) ? ' · <span class="is-over">' . te('adm.quote.expired') . '</span>' : '' ?></p>
        <p class="card__price"><?= quote_money((float) $r['total']) ?></p>
        <div class="item__actions">
          <a href="<?= e($self . '?id=' . $r['id'] . '&edit=1') ?>" class="btn btn--small"><?= te('adm.edit') ?></a>
          <a href="<?= e($self . '?copy=' . $r['id']) ?>" class="btn btn--small btn--ghost"><?= te('adm.quote.copy') ?></a>
          <?= $deleteForm($r) ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</main></body></html>
<?php exit; endif;

// ---------- Načtení ----------
$quote = quote_load($id);
if ($id && !$quote) { http_response_code(404); exit(te('adm.quote.not_found')); }
$copy = !$quote && $action === '' ? quote_load((int) ($_GET['copy'] ?? 0)) : null;
if ($quote || $copy) $inqId = (int) ($quote ?? $copy)['inquiry_id'];
$inquiry = $inqId ? (q("SELECT * FROM inquiries WHERE id = ?", [$inqId])->fetch() ?: null) : null;

if ($action === 'save') {                                      // po chybě: vrátit, co admin vyplnil
    $d = [];
    foreach (QUOTE_FIELDS as $f) $d[$f] = post($f, 5000);
    $d['items'] = array_values(array_filter((array) ($_POST['items'] ?? []), 'is_array'));
} elseif ($quote) {
    $d = $quote['d'] + array_fill_keys(QUOTE_FIELDS, '') + ['items' => []];
} elseif ($copy) {
    $d = ['date' => date('Y-m-d'), 'valid_until' => date('Y-m-d', strtotime('+30 days'))] + $copy['d'] + array_fill_keys(QUOTE_FIELDS, '') + ['items' => []];
} else {
    $iv = [];
    if ($inquiry) foreach ((array) json_decode((string) $inquiry['data'], true) as $k => $row) $iv[$k] = (string) ($row['value'] ?? '');
    $area = quote_num($iv['area'] ?? '') > 0 ? $iv['area'] : '';
    $d = array_merge(array_fill_keys(QUOTE_FIELDS, ''), [
        'client_name'  => (string) ($inquiry['name'] ?? ''),
        'client_phone' => (string) ($inquiry['phone'] ?? ''),
        'client_email' => (string) ($inquiry['email'] ?? ''),
        'place'        => (string) ($inquiry['location'] ?? ''),
        'area'         => $area,
        'date'         => date('Y-m-d'),
        'valid_until'  => date('Y-m-d', strtotime('+30 days')),
        'vat_rate'     => (string) (props()['inv.vat_rate']['value_cs'] ?? '21'),
        'items'        => [],
    ]);
    foreach (QUOTE_KINDS as $k => [$unit, $priceKey]) {
        if ($k === 'other') continue;
        // množství malování se z plochy nepředvyplňuje – běžně se nedělá spolu se stěrkou
        $d['items'][] = ['kind' => $k, 'desc' => '', 'qty' => $unit === 'm²' && $k !== 'paint' ? $area : '', 'unit' => $unit,
                         'price' => (string) (props()[$priceKey]['value_cs'] ?? '')];
    }
}

// ---------- Hotová kalkulace k tisku ----------
if ($quote && !$edit && !$errors):
    $rate = (int) $d['vat_rate'];
    $tot  = quote_doc_totals($d);
?><!doctype html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($quote['number']) ?> – <?= te('adm.quote.doc_title') ?> – <?= e($d['client_name']) ?></title>
<link rel="stylesheet" href="<?= e(asset('css/doc.css')) ?>"><link rel="stylesheet" href="<?= e(asset('css/doc-invoice.css')) ?>">
</head>
<body>
<div class="toolbar">
  <span><?= e($quote['number']) ?><?php if (!defined('PUBLIC_DOC')): ?> · <?= te('adm.quote.st_' . $quote['status']) ?><?= $quote['replied_at'] ? ' ' . e(date('j. n. Y H:i', strtotime($quote['replied_at']))) : ($quote['sent_at'] && $quote['status'] === 'sent' ? ' ' . e(date('j. n. Y H:i', strtotime($quote['sent_at']))) : '') ?><?php endif; ?></span>
  <?php if (defined('PUBLIC_DOC')): ?><a href="<?= e(PUBLIC_DOC) ?>"><?= te('track.back') ?></a><?php else: ?>
  <a href="<?= e($self . '?list=1') ?>"><?= te('adm.quote.list_title') ?></a>
  <?php if ($inquiry): ?><a href="<?= e(url('admin/?tab=inquiries#q' . $inqId)) ?>"><?= te('adm.quote.inquiry', ['id' => $inqId]) ?></a><?php endif; ?>
  <a href="<?= e($self . '?id=' . $id . '&edit=1') ?>"><?= te('adm.edit') ?></a>
  <a href="<?= e($self . '?copy=' . $id) ?>"><?= te('adm.quote.copy') ?></a>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= $id ?>">
    <select name="status" onchange="this.form.submit()" aria-label="<?= te('adm.invoice.x_state') ?>"><?php foreach (QUOTE_STATUSES as $st): ?><option value="<?= $st ?>"<?= $quote['status'] === $st ? ' selected' : '' ?>><?= te('adm.quote.st_' . $st) ?></option><?php endforeach; ?></select></form>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="send"><input type="hidden" name="id" value="<?= $id ?>">
    <button type="submit"><?= te($quote['sent_at'] ? 'adm.invoice.resend_btn' : 'adm.invoice.send_btn') ?></button></form>
  <a href="<?= e(url('admin/contract.php?quote=' . $id)) ?>"><?= te('adm.quote.to_contract') ?></a>
  <a href="<?= e(url('admin/invoice.php?quote=' . $id)) ?>"><?= te('adm.contract.invoice') ?></a>
  <?php endif; ?>
  <button type="button" class="primary" onclick="window.print()"><?= te('adm.contract.print') ?></button>
</div>
<?php if (!defined('PUBLIC_DOC')): ?>
  <?php if ($flash = flash('quote')): ?><div class="flash" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php else: ?>
  <div class="flash quote-reply" role="status">
    <?php if ($quote['status'] === 'accepted'): ?><?= te('track.quote_accepted') ?>
    <?php elseif ($quote['status'] === 'rejected'): ?><?= te('track.quote_rejected') ?>
    <?php elseif (quote_expired($d)): ?><?= te('track.quote_expired') ?>
    <?php else: ?><p><?= te('track.quote_ask') ?></p>
      <form method="post" action="<?= e(PUBLIC_DOC . '&quote=' . $id) ?>"><?= csrf_field() ?>
        <button name="quote_reply" value="accept" class="primary"><?= te('track.quote_accept') ?></button>
        <button name="quote_reply" value="reject"><?= te('track.quote_reject') ?></button></form>
    <?php endif; ?>
  </div>
<?php endif; ?>
<article class="sheet">
  <div class="head"><h1><?= te('adm.quote.doc_title') ?></h1><div class="no"><?= te('adm.invoice.number') ?><strong><?= e($quote['number']) ?></strong></div></div>
  <div class="parties">
    <div class="party"><b class="role"><?= te('adm.invoice.supplier') ?></b><p><strong><?= e(site('owner')) ?></strong></p><p><?= e(site('address')) ?></p>
      <p><?= te('footer.ico') ?> <?= e(site('ico')) ?><?= site('dic') !== '' ? ' · DIČ ' . e(site('dic')) : '' ?></p>
      <p class="muted"><?= e(site('phone')) ?> · <?= e(site('email')) ?></p></div>
    <div class="party"><b class="role"><?= te('adm.quote.client') ?></b><p><strong><?= e($d['client_name']) ?></strong></p><p><?= e($d['client_address']) ?></p>
      <?php if ($d['client_ico'] !== '' || $d['client_dic'] !== ''): ?><p><?= e(implode(' · ', array_filter([$d['client_ico'] !== '' ? 'IČO ' . $d['client_ico'] : '', $d['client_dic'] !== '' ? 'DIČ ' . $d['client_dic'] : '']))) ?></p><?php endif; ?>
      <p class="muted"><?= e(implode(' · ', array_filter([$d['client_phone'], $d['client_email']]))) ?></p></div>
  </div>
  <p class="doc-line"><?= te('adm.quote.date') ?>: <strong><?= e(quote_date($d['date'])) ?></strong><?php if ($d['valid_until'] !== ''): ?> · <?= te('adm.quote.valid_until') ?>: <strong><?= e(quote_date($d['valid_until'])) ?></strong><?php endif; ?></p>
  <?php if ($d['place'] !== ''): ?><p class="doc-line"><?= te('adm.quote.place') ?>: <strong><?= e($d['place']) ?></strong></p><?php endif; ?>
  <table>
    <tr><th><?= te('adm.invoice.th_desc') ?></th><th class="r"><?= te('adm.invoice.th_qty') ?></th><th class="r"><?= te($vatPayer ? 'adm.invoice.th_price_net' : 'adm.invoice.th_price') ?></th><th class="r"><?= te($vatPayer ? 'adm.invoice.th_total_net' : 'adm.invoice.th_total') ?></th></tr>
    <?php foreach ($d['items'] as $it): ?>
      <tr><td><?= e(quote_item_label($it)) ?></td><td class="r"><?= e(quote_qty((float) $it['qty']) . ' ' . $it['unit']) ?></td>
        <td class="r"><?= quote_money((float) $it['price']) ?></td><td class="r"><?= quote_money(round($it['qty'] * $it['price'], 2)) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <div class="sum"><div></div><table>
    <?php if (count($tot['kinds']) > 1): foreach ($tot['kinds'] as $k => $v): ?><tr><td class="muted"><?= te('adm.quote.kind_' . $k) ?></td><td class="r muted"><?= quote_money($v) ?></td></tr><?php endforeach; endif; ?>
    <?php if ($tot['discount'] > 0): ?><tr><td><?= te('adm.quote.discount_row', ['pct' => $d['discount']]) ?></td><td class="r">−<?= quote_money($tot['discount']) ?></td></tr><?php endif; ?>
    <?php if ($rate): ?>
      <tr><td><?= te('adm.quote.net') ?></td><td class="r"><?= quote_money($tot['net']) ?></td></tr>
      <tr><td><?= te('adm.invoice.vat', ['rate' => $rate]) ?></td><td class="r"><?= quote_money($tot['vat']) ?></td></tr>
    <?php endif; ?>
    <tr class="total"><td><?= te('adm.invoice.total') ?></td><td class="r"><?= quote_money($tot['total']) ?></td></tr>
  </table></div>
  <?php if ($d['note'] !== ''): ?><p class="note"><?= e($d['note']) ?></p><?php endif; ?>
</article>
</body>
</html>
<?php exit; endif;

// ---------- Formulář ----------
$fld = fn(string $name, string $label, string $type = 'text', string $extra = ''): string =>
    '<label>' . $label . '<input type="' . $type . '" name="' . $name . '" value="' . e((string) ($d[$name] ?? '')) . '"' . $extra . '></label>';
$str = fn(array $it, string $k): string => is_scalar($it[$k] ?? null) ? ($k === 'unit' ? (string) $it[$k] : str_replace('.', ',', (string) $it[$k])) : '';
$items = $d['items'] ?: [['kind' => 'work', 'unit' => 'm²']];
$title = $quote ? t('adm.quote.edit_title', ['number' => $quote['number']]) : t('adm.quote.new_title');
echo $head($title); ?>
  <p><a href="<?= e($self . '?list=1') ?>">← <?= te('adm.quote.list_title') ?></a></p>
  <h1><?= e($title) ?></h1>
  <?php if ($errors): ?><div class="alert alert--err settings-note" role="alert"><?php foreach ($errors as $er): ?><div><?= e($er) ?></div><?php endforeach; ?></div><?php endif; ?>

  <?php if ($quote && $quote['status'] !== 'draft'): ?><div class="alert alert--info settings-note"><?= te('adm.quote.edit_warn') ?></div><?php endif; ?>
  <form method="post" class="form panel" action="<?= e($self . ($quote ? '?id=' . $id . '&edit=1' : ($inqId ? '?inquiry=' . $inqId : ''))) ?>" data-quote>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="inquiry_id" value="<?= $inqId ?>">

    <fieldset class="settings-sec">
      <legend><?= te('adm.quote.client') ?></legend>
      <div class="form__grid">
        <?= $fld('client_name', te('adm.contract.f_client_name'), 'text', ' required') ?>
        <?= $fld('client_phone', te('adm.contract.f_phone'), 'tel') ?>
        <?= $fld('client_email', te('adm.contract.f_email'), 'email') ?>
        <?= $fld('client_address', te('adm.quote.address')) ?>
        <?= $fld('client_ico', t('adm.contract.f_ico')) ?>
        <?= $fld('client_dic', t('adm.contract.f_dic')) ?>
      </div>
      <?php if (!$quote && !$inqId): ?>
        <label class="check"><input type="checkbox" name="make_inquiry" value="1"<?= $action !== 'save' || !empty($_POST['make_inquiry']) ? ' checked' : '' ?>><span><?= te('adm.quote.make_inquiry') ?></span></label>
      <?php endif; ?>
    </fieldset>

    <fieldset class="settings-sec">
      <legend><?= te('adm.contract.work') ?></legend>
      <div class="form__grid">
        <?= $fld('place', te('adm.quote.place')) ?>
        <?= $fld('area', te('adm.quote.area'), 'text', ' inputmode="decimal" data-area') ?>
        <?= $fld('date', te('adm.quote.date'), 'date') ?>
        <?= $fld('valid_until', te('adm.quote.valid_until'), 'date') ?>
      </div>
    </fieldset>

    <fieldset class="settings-sec">
      <legend><?= te('adm.invoice.items') ?></legend>
      <p class="muted"><?= te('adm.quote.items_hint') ?> <a href="<?= e(url('admin/?tab=settings&grp=inv')) ?>"><?= te('adm.quote.rates_link') ?></a>.</p>
      <div class="inv-items" data-items>
        <?php $cols = ['kind' => t('adm.quote.kind'), 'desc' => t('adm.invoice.th_desc'), 'qty' => t('adm.invoice.th_qty'), 'unit' => t('adm.invoice.th_unit'),
                       'price' => t($vatPayer ? 'adm.invoice.th_price_net' : 'adm.invoice.th_price')]; ?>
        <div class="quote-row quote-row--head" aria-hidden="true"><?php foreach ($cols as $c): ?><span><?= e($c) ?></span><?php endforeach; ?><span class="r"><?= te('adm.invoice.th_total') ?></span><span></span></div>
        <?php foreach ($items as $i => $it): ?>
          <div class="quote-row" data-row>
            <label><span class="inv-label"><?= e($cols['kind']) ?></span><select name="items[<?= $i ?>][kind]"><?php foreach (QUOTE_KINDS as $k => [$unit, $priceKey]): ?><option value="<?= $k ?>" data-unit="<?= e($unit) ?>" data-price="<?= e((string) (props()[$priceKey]['value_cs'] ?? '')) ?>"<?= ($it['kind'] ?? '') === $k ? ' selected' : '' ?>><?= te('adm.quote.kind_' . $k) ?></option><?php endforeach; ?></select></label>
            <label><span class="inv-label"><?= e($cols['desc']) ?></span><input type="text" name="items[<?= $i ?>][desc]" maxlength="500" value="<?= e(is_string($it['desc'] ?? null) ? $it['desc'] : '') ?>"></label>
            <?php foreach (['qty', 'unit', 'price'] as $k): ?>
              <label><span class="inv-label"><?= e($cols[$k]) ?></span><input type="text" name="items[<?= $i ?>][<?= $k ?>]" value="<?= e($str($it, $k)) ?>"<?= $k === 'unit' ? ' maxlength="20"' : ' inputmode="decimal"' ?>></label>
            <?php endforeach; ?>
            <output class="r" data-line></output>
            <button type="button" class="btn btn--small btn--ghost" data-remove aria-label="<?= te('adm.delete') ?>">×</button>
          </div>
        <?php endforeach; ?>
      </div>
      <button type="button" class="btn btn--small btn--ghost" data-add><?= te('adm.invoice.add_item') ?></button>
      <div class="form__grid">
        <?= $fld('discount', te('adm.quote.discount'), 'text', ' inputmode="decimal" data-discount') ?>
        <?php if ($vatPayer): ?><label><?= te('adm.contract.f_vat') ?><select name="vat_rate" data-rate><?php foreach (['21' => 'adm.contract.vat21', '12' => 'adm.contract.vat12', '0' => 'adm.contract.vat0'] as $k => $l): ?><option value="<?= $k ?>"<?= (string) $d['vat_rate'] === (string) $k ? ' selected' : '' ?>><?= te($l) ?></option><?php endforeach; ?></select></label><?php endif; ?>
      </div>
      <p class="quote-sum" data-sum aria-live="polite"></p>
    </fieldset>

    <label><?= te('adm.quote.note') ?><textarea name="note" rows="3"><?= e($d['note']) ?></textarea></label>
    <button class="btn" type="submit"><?= te($quote ? 'adm.contract.save' : 'adm.quote.create') ?></button>
  </form>
</main>
<script>
(function () {
  var form = document.querySelector('[data-quote]'), box = form.querySelector('[data-items]'), out = form.querySelector('[data-sum]');
  var rate = form.querySelector('[data-rate]'), area = form.querySelector('[data-area]'), disc = form.querySelector('[data-discount]');
  var T = <?= json_encode(['discount' => t('adm.quote.discount_short'), 'net' => t('adm.quote.net'), 'vat' => t('adm.invoice.th_vat'), 'total' => t('adm.invoice.total')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  var fmt = new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'CZK' });
  var num = function (v) { return parseFloat(String(v || '').replace(/\s/g, '').replace(',', '.')) || 0; };
  var get = function (row, k) { return row.querySelector('[name$="[' + k + ']"]'); };
  var r2 = function (n) { return Math.round((n + Number.EPSILON) * 100) / 100; };
  function rows() { return Array.prototype.slice.call(box.querySelectorAll('[data-row]')); }
  function sum() {
    var net = 0, kinds = {}, names = {};
    rows().forEach(function (row) {
      var on = num(get(row, 'qty').value) > 0 && get(row, 'price').value.trim() !== '', kind = get(row, 'kind');
      var line = on ? r2(num(get(row, 'qty').value) * num(get(row, 'price').value)) : 0;
      row.querySelector('[data-line]').textContent = on ? fmt.format(line) : '—';
      if (on) { kinds[kind.value] = (kinds[kind.value] || 0) + line; names[kind.value] = kind.options[kind.selectedIndex].text; }
      net += line;
    });
    var off = r2(r2(net) * Math.max(0, Math.min(100, num(disc.value))) / 100);
    net = r2(r2(net) - off);
    var r = rate ? num(rate.value) : 0, vat = r2(net * r / 100);
    var parts = Object.keys(kinds).map(function (k) { return names[k] + ': ' + fmt.format(kinds[k]); });
    if (off) parts.push(T.discount + ': −' + fmt.format(off));
    if (r) parts.push(T.net + ': ' + fmt.format(net), T.vat + ' ' + r + ' %: ' + fmt.format(vat));
    out.textContent = '';
    parts.forEach(function (p) { var s = document.createElement('span'); s.textContent = p; out.appendChild(s); });
    var b = document.createElement('strong'); b.textContent = T.total + ': ' + fmt.format(r2(net + vat)); out.appendChild(b);
  }
  function renumber() {
    rows().forEach(function (row, i) {
      row.querySelectorAll('[name^="items["]').forEach(function (el) { el.name = el.name.replace(/^items\[\d+\]/, 'items[' + i + ']'); });
    });
  }
  // jednotka a výchozí cena podle druhu položky
  function preset(row) {
    var kind = get(row, 'kind'), o = kind.options[kind.selectedIndex];
    get(row, 'unit').value = o.dataset.unit; get(row, 'price').value = o.dataset.price;
  }
  form.querySelector('[data-add]').addEventListener('click', function () {
    var row = rows().pop().cloneNode(true);
    row.querySelectorAll('input').forEach(function (el) { el.value = ''; });
    get(row, 'kind').value = 'other';
    box.appendChild(row); preset(row); renumber(); get(row, 'kind').focus(); sum();
  });
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-remove]');
    if (!b || rows().length < 2) return;
    b.closest('[data-row]').remove(); renumber(); sum();
  });
  box.addEventListener('change', function (ev) { if (ev.target.tagName === 'SELECT') { preset(ev.target.closest('[data-row]')); sum(); } });
  // plocha se propíše do řádků v m² (kromě malování – to má obvykle jinou výměru)
  area.addEventListener('input', function () {
    rows().forEach(function (row) { if (get(row, 'unit').value.trim() === 'm²' && get(row, 'kind').value !== 'paint') get(row, 'qty').value = area.value; });
  });
  form.addEventListener('input', sum);
  form.addEventListener('change', sum);
  sum();
})();
</script>
</body>
</html>
