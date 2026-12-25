<?php
declare(strict_types=1);

// ---------------------------------------------------------------
// Kalkulace zakázky (admin/quote.php): práce, malování, doprava, materiál
// Načítá se i ve smlouvě a faktuře, které z kalkulace přebírají zákazníka a ceny.
// ---------------------------------------------------------------

/** Druh položky => [výchozí jednotka, vlastnost s výchozí cenou (Nastavení → Faktury)] */
const QUOTE_KINDS = [
    'work'      => ['m²', 'inv.calc_work'],
    'paint'     => ['m²', 'inv.calc_paint'],
    'material'  => ['m²', 'inv.calc_material'],
    'transport' => ['km', 'inv.calc_transport'],
    'other'     => ['ks', ''],
];

/** Stav kalkulace; zákazník přes svůj odkaz vidí všechny kromě konceptu */
const QUOTE_STATUSES = ['draft', 'sent', 'accepted', 'rejected'];

function quote_num(string $v): float { return (float) str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], $v); }
function quote_money(float $v): string { return number_format($v, 2, ',', "\u{00A0}") . "\u{00A0}Kč"; }
function quote_qty(float $v): string { return rtrim(rtrim(number_format($v, 2, ',', "\u{00A0}"), '0'), ','); }

/** Součty: podle druhu, sleva (%), bez DPH, DPH, celkem. $rate = 0 u neplátce DPH */
function quote_totals(array $items, int $rate, float $discount = 0.0): array
{
    $kinds = [];
    foreach ($items as $it) $kinds[$it['kind']] = ($kinds[$it['kind']] ?? 0.0) + round($it['qty'] * $it['price'], 2);
    $kinds = array_filter(array_replace(array_fill_keys(array_keys(QUOTE_KINDS), null), $kinds), fn($v) => $v !== null);
    $sub = round(array_sum($kinds), 2);
    $off = round($sub * max(0, min(100, $discount)) / 100, 2);
    $net = round($sub - $off, 2);
    $vat = round($net * $rate / 100, 2);
    return ['kinds' => $kinds, 'sub' => $sub, 'discount' => $off, 'net' => $net, 'vat' => $vat, 'total' => round($net + $vat, 2)];
}

/** Uložená kalkulace i s rozbalenými údaji v 'd', nebo null */
function quote_load(int $id): ?array
{
    $row = $id ? q("SELECT * FROM quotes WHERE id = ?", [$id])->fetch() : null;
    return $row ? $row + ['d' => (array) json_decode((string) $row['data'], true)] : null;
}

/** Popis položky pro smlouvu a fakturu: „Malířské práce – obývací pokoj“ */
function quote_item_label(array $it): string
{
    $kind = t('adm.quote.kind_' . $it['kind']);
    return $it['desc'] === '' || $it['desc'] === $kind ? $kind : $kind . ' – ' . $it['desc'];
}

/** Součty uložené kalkulace */
function quote_doc_totals(array $d): array
{
    return quote_totals($d['items'], (int) $d['vat_rate'], quote_num((string) ($d['discount'] ?? '')));
}

/** Odeslaná kalkulace po datu platnosti (už ji nejde přijmout) */
function quote_expired(array $d): bool
{
    return ($d['valid_until'] ?? '') !== '' && $d['valid_until'] < date('Y-m-d');
}

function quote_status_html(string $status): string
{
    return '<span class="status status--q-' . e($status) . '">' . te('adm.quote.st_' . $status) . '</span>';
}

/** Založí poptávku z údajů kalkulace (nový zákazník), aby na ni šla navázat smlouva, faktura a soukromý odkaz */
function quote_make_inquiry(array $d): int
{
    $vals = ['name' => $d['client_name'], 'email' => $d['client_email'], 'phone' => $d['client_phone'],
             'location' => $d['place'] ?: $d['client_address'], 'area' => $d['area'], 'message' => $d['note']];
    $data = [];
    foreach (form_fields() as $f) $data[$f['fkey']] = ['label' => $f['label_cs'], 'value' => $vals[$f['fkey']] ?? ''];
    $custId = $d['client_email'] !== '' ? (q("SELECT id FROM customers WHERE email = ?", [$d['client_email']])->fetchColumn() ?: null) : null;
    q("INSERT INTO inquiries (customer_id, name, email, phone, location, message, data, source, lang, status, is_read) VALUES (?,?,?,?,?,?,?,?,'cs','in_progress',1)", [
        $custId, mb_substr($vals['name'], 0, 120), mb_substr($vals['email'], 0, 160), mb_substr($vals['phone'], 0, 40) ?: null,
        mb_substr($vals['location'], 0, 160) ?: null, $vals['message'] ?: null, json_encode($data, JSON_UNESCAPED_UNICODE), 'kalkulace']);
    return (int) db()->lastInsertId();
}

/** Odpověď zákazníka na odeslanou kalkulaci (přijmout / odmítnout). Platí jen jednou a jen do data platnosti. */
function quote_customer_reply(array $quote, bool $accept): bool
{
    if ($quote['status'] !== 'sent' || quote_expired($quote['d'])) return false;
    $st = q("UPDATE quotes SET status = ?, replied_at = NOW() WHERE id = ? AND status = 'sent'", [$accept ? 'accepted' : 'rejected', $quote['id']]);
    if (!$st->rowCount()) return false;
    q("UPDATE inquiries SET is_read = 0, updated_at = NOW() WHERE id = ?", [(int) $quote['inquiry_id']]);
    $to = (string) ($GLOBALS['CONFIG']['notify_email'] ?? '');
    if ($to !== '') {
        $what = $accept ? 'přijal(a)' : 'odmítl(a)';
        send_mail($to, "Kalkulace {$quote['number']}: zákazník ji $what",
            "{$quote['d']['client_name']} $what kalkulaci {$quote['number']} (" . quote_money((float) $quote['total']) . ").\n\n" . abs_url(url('admin/quote.php?id=' . $quote['id'])),
            $quote['d']['client_email']);
    }
    return true;
}

function next_quote_number(): string
{
    $pre = 'KAL-' . date('Y') . '-';
    $n = 0;
    foreach (q("SELECT number FROM quotes WHERE number LIKE ?", [$pre . '%'])->fetchAll() as $r) $n = max($n, (int) substr($r['number'], strlen($pre)));
    return $pre . sprintf('%03d', $n + 1);
}
