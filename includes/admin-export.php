<?php
declare(strict_types=1);
require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/quote.php';

/** Číslo z textu („25,5“) jako číselná buňka, ostatní jako text */
function export_value(string $v): array
{
    return preg_match('~^\d{1,9}([.,]\d{1,4})?$~', $v) ? ['n' => (float) str_replace(',', '.', $v)] : ['s' => $v];
}

/** Registrovaní zákazníci → Excel (bez hesel a tokenů) */
function export_customers(): never
{
    $rows = q("SELECT c.id, c.name, c.email, c.phone, c.location, c.lang, c.email_verified_at, c.is_active, c.last_login, c.created_at,
                      (SELECT COUNT(*) FROM inquiries i WHERE i.customer_id = c.id) AS n FROM customers c ORDER BY c.created_at DESC, c.id DESC")->fetchAll();
    $out = [];
    foreach ($rows as $c) {
        $out[] = [['i' => (int) $c['id']], ['s' => $c['name']], ['s' => $c['email']], ['s' => t($c['email_verified_at'] ? 'adm.cust.verified' : 'adm.cust.unverified')],
                  ['s' => (string) $c['phone']], ['s' => (string) $c['location']], ['i' => (int) $c['n']], ['d' => substr((string) $c['created_at'], 0, 10)],
                  $c['last_login'] ? ['d' => substr((string) $c['last_login'], 0, 10)] : null, ['s' => strtoupper($c['lang'])],
                  ['s' => t($c['is_active'] ? 'adm.export.active' : 'adm.export.blocked')]];
    }
    $head = array_map('t', ['adm.export.id', 'adm.export.name', 'adm.export.email', 'adm.export.email_state', 'adm.export.phone', 'adm.f_location', 'adm.cust.th_inquiries',
        'adm.cust.th_registered', 'adm.cust.th_login', 'adm.export.lang', 'adm.export.account']);
    xlsx_download('zakaznici-' . date('Y-m-d'), t('adm.tab.customers'), $head, $out);
}

/** Poptávky → Excel; $status = filtr z přehledu ('' = všechny). Každé pole formuláře má vlastní sloupec. */
function export_inquiries(string $status): never
{
    $rows = q("SELECT id, name, email, phone, data, source, lang, status, created_at FROM inquiries" . ($status !== '' ? ' WHERE status = ?' : '') . " ORDER BY created_at DESC, id DESC",
        $status !== '' ? [$status] : [])->fetchAll();
    // nejnovější kalkulace a smlouva ke každé poptávce (řazeno vzestupně → poslední přepíše starší)
    $quotes = $contracts = [];
    foreach (q("SELECT inquiry_id, number, total FROM quotes WHERE inquiry_id IS NOT NULL ORDER BY id")->fetchAll() as $x) $quotes[$x['inquiry_id']] = $x;
    foreach (q("SELECT inquiry_id, number, data FROM contracts WHERE inquiry_id IS NOT NULL ORDER BY id")->fetchAll() as $x) $contracts[$x['inquiry_id']] = $x;

    // sloupce: pole formuláře v jeho pořadí, za nimi už zrušená pole, která u starších poptávek mají hodnotu
    $own  = ['name' => 1, 'email' => 1, 'phone' => 1];
    $cols = [];
    foreach (form_fields() as $f) if (!isset($own[$f['fkey']])) $cols[$f['fkey']] = (string) $f['label_cs'];
    foreach ($rows as &$r) {
        $r['d'] = json_decode((string) $r['data'], true) ?: [];
        foreach ($r['d'] as $k => $d) if (!isset($own[$k]) && !isset($cols[$k]) && ($d['value'] ?? '') !== '') $cols[$k] = (string) ($d['label'] ?? $k);
    }
    unset($r);

    $out = [];
    foreach ($rows as $r) {
        $line = [['i' => (int) $r['id']], ['d' => substr((string) $r['created_at'], 0, 10)], ['s' => t('adm.status.' . $r['status'])],
                 ['s' => $r['name']], ['s' => $r['email']], ['s' => (string) $r['phone']]];
        foreach ($cols as $k => $label) $line[] = export_value((string) ($r['d'][$k]['value'] ?? ''));
        $qt = $quotes[$r['id']] ?? null;
        $cn = $contracts[$r['id']] ?? null;
        $cd = $cn ? (array) json_decode((string) $cn['data'], true) : [];
        $net = quote_num((string) ($cd['price_net'] ?? '0'));
        array_push($line, $qt ? ['s' => $qt['number']] : null, $qt ? ['n' => (float) $qt['total']] : null,
            $cn ? ['s' => $cn['number']] : null, $cn ? ['n' => round($net * (1 + (int) ($cd['vat_rate'] ?? 0) / 100), 2)] : null,
            ['s' => (string) $r['source']], ['s' => strtoupper($r['lang'])]);
        $out[] = $line;
    }
    $tr = fn(array $keys) => array_map('t', $keys);
    $head = array_merge($tr(['adm.export.id', 'adm.export.received', 'adm.export.status', 'adm.export.name', 'adm.export.email', 'adm.export.phone']), array_values($cols),
        $tr(['adm.export.quote', 'adm.export.quote_total', 'adm.export.contract', 'adm.export.contract_total', 'adm.export.source', 'adm.export.lang']));
    xlsx_download('poptavky-' . ($status !== '' ? $status . '-' : '') . date('Y-m-d'), t('adm.tab.inquiries'), $head, $out);
}
