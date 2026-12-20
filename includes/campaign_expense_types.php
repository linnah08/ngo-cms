<?php
/**
 * Expense types („Видове разходи“) — each campaign keeps its own list, set on
 * Admin → Кампании. A volunteer expense paid from a campaign points at one of
 * its types (volunteer_expenses.expense_type_id); expenses paid from the
 * program or bazaars have no type. A campaign with no types can't have its
 * volunteer expenses filled in until some are added.
 *
 * volunteer_expenses.category holds a hint: the receipt reader's own word for
 * the expense, or one of the six old fixed codes on rows from before types
 * were per campaign. When the row's campaign is known, a type whose name
 * matches the hint is picked for it.
 */

require_once dirname(__DIR__) . '/admin/includes/db.php';

const CAMPAIGN_EXPENSE_TYPE_MAX = 100;   // VARCHAR(100)

/** The old fixed types — only to name the hint on rows from before 061_campaign_expense_types.sql. */
const VOLUNTEER_LEGACY_CATEGORIES = [
    'fee'          => ['такса', 'fee'],
    'transport'    => ['транспорт', 'transport'],
    'food'         => ['храна', 'food'],
    'dentist'      => ['зъболекар', 'dentist'],
    'bank_account' => ['банкова сметка', 'bank account'],
    'other'        => ['друго', 'other'],
];

/**
 * A campaign's types in their order. Hidden (removed) ones only with
 * $withRemoved — a row that already uses one still has to show its name.
 *
 * @return list<array{id:int, campaign_id:int, label:string, label_en:string, removed:bool}>
 */
function campaign_expense_types(PDO $pdo, int $campaignId, bool $withRemoved = false): array
{
    $st = $pdo->prepare('SELECT id, campaign_id, label, label_en, removed_at FROM campaign_expense_types
                          WHERE campaign_id = ?' . ($withRemoved ? '' : ' AND removed_at IS NULL') . '
                          ORDER BY removed_at IS NOT NULL, sort_order, id');
    $st->execute([$campaignId]);
    return array_map(fn($r) => [
        'id'          => (int) $r['id'],
        'campaign_id' => (int) $r['campaign_id'],
        'label'       => (string) $r['label'],
        'label_en'    => (string) $r['label_en'],
        'removed'     => $r['removed_at'] !== null,
    ], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Whether $typeId is a type of this campaign that can still be picked. */
function campaign_expense_type_is_active(PDO $pdo, int $typeId, int $campaignId): bool
{
    if ($typeId <= 0 || $campaignId <= 0) return false;
    $st = $pdo->prepare('SELECT 1 FROM campaign_expense_types WHERE id = ? AND campaign_id = ? AND removed_at IS NULL');
    $st->execute([$typeId, $campaignId]);
    return (bool) $st->fetchColumn();
}

/**
 * A type's key on the campaign form: "t<id>" for a saved type, "n<number>" for
 * one added on the page and not saved yet. An expense row names its type by
 * this key, so it can pick a type added in the same save. Anything else is ''.
 */
function campaign_expense_type_key_clean(mixed $key): string
{
    return is_string($key) && preg_match('/^[tn][0-9]{1,9}$/', $key) ? $key : '';
}

/** The type rows from the campaign form (parallel type_* arrays), in the order shown. */
function campaign_expense_types_from_post(array $post): array
{
    $rows = [];
    foreach ((array) ($post['type_label'] ?? []) as $i => $label) {
        $rows[] = [
            'id'       => (int) ($post['type_id'][$i] ?? 0),
            'key'      => campaign_expense_type_key_clean($post['type_key'][$i] ?? ''),
            'label'    => (string) $label,
            'label_en' => (string) ($post['type_label_en'][$i] ?? ''),
        ];
    }
    return $rows;
}

/**
 * The type rows, checked: empty rows are left out; a row with only an English
 * name, a name that is too long or one that repeats another stops the save
 * with a message naming the row (1-based).
 *
 * @return list<array{id:int, key:string, label:string, label_en:string}>
 */
function campaign_expense_types_clean(array $rows): array
{
    $out  = [];
    $seen = [];
    foreach (array_values($rows) as $i => $r) {
        $label = trim(preg_replace('/\s+/u', ' ', (string) ($r['label'] ?? '')));
        $en    = trim(preg_replace('/\s+/u', ' ', (string) ($r['label_en'] ?? '')));
        if ($label === '' && $en === '') continue;
        $n = $i + 1;
        if ($label === '') throw new InvalidArgumentException("Вид разход, ред $n: напиши името на български.");
        if (mb_strlen($label) > CAMPAIGN_EXPENSE_TYPE_MAX || mb_strlen($en) > CAMPAIGN_EXPENSE_TYPE_MAX) {
            throw new InvalidArgumentException("Вид разход, ред $n: името е твърде дълго (до " . CAMPAIGN_EXPENSE_TYPE_MAX . ' знака).');
        }
        $key = mb_strtolower($label);
        if (isset($seen[$key])) throw new InvalidArgumentException("Вид разход, ред $n: „{$label}“ вече го има в списъка.");
        $seen[$key] = true;
        $out[] = ['id' => max(0, (int) ($r['id'] ?? 0)), 'key' => campaign_expense_type_key_clean($r['key'] ?? ''),
                  'label' => $label, 'label_en' => $en];
    }
    return $out;
}

/**
 * Save a campaign's types as listed: existing ones are renamed and reordered
 * (an id that isn't this campaign's is treated as a new type), new ones added,
 * and the ones left out removed — hidden when an expense uses them (a volunteer
 * expense, a hand-typed one, or one of $keepIds the caller is about to save),
 * so it keeps its name, deleted otherwise. Then untyped volunteer expenses of
 * the campaign get a matching type where there is one.
 *
 * Returns each row's form key (see campaign_expense_type_key_clean) => its id.
 *
 * @param list<int> $keepIds
 * @return array<string,int>
 */
function campaign_expense_types_save(PDO $pdo, int $campaignId, array $rows, array $keepIds = []): array
{
    $rows = campaign_expense_types_clean($rows);
    $own  = [];
    foreach (campaign_expense_types($pdo, $campaignId, true) as $t) $own[$t['id']] = $t;

    $began = !$pdo->inTransaction();
    if ($began) $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE campaign_expense_types SET label = ?, label_en = ?, sort_order = ?, removed_at = NULL WHERE id = ? AND campaign_id = ?');
        $ins = $pdo->prepare('INSERT INTO campaign_expense_types (campaign_id, label, label_en, sort_order) VALUES (?, ?, ?, ?)');
        $kept = [];
        $keys = [];
        foreach ($rows as $i => $r) {
            if ($r['id'] > 0 && isset($own[$r['id']]) && !isset($kept[$r['id']])) {
                $upd->execute([$r['label'], $r['label_en'], $i + 1, $r['id'], $campaignId]);
                $kept[$r['id']] = true;
                $newId = $r['id'];
            } else {
                $ins->execute([$campaignId, $r['label'], $r['label_en'], $i + 1]);
                $newId = (int) $pdo->lastInsertId();
            }
            if ($r['key'] !== '') $keys[$r['key']] = $newId;
        }
        $keep = array_flip(array_map('intval', $keepIds));
        $used = $pdo->prepare('SELECT 1 FROM volunteer_expenses WHERE expense_type_id = ?
                               UNION ALL SELECT 1 FROM campaign_expenses WHERE expense_type_id = ? LIMIT 1');
        $hide = $pdo->prepare('UPDATE campaign_expense_types SET removed_at = NOW() WHERE id = ? AND removed_at IS NULL');
        $del  = $pdo->prepare('DELETE FROM campaign_expense_types WHERE id = ?');
        foreach ($own as $id => $t) {
            if (isset($kept[$id])) continue;
            $used->execute([$id, $id]);
            if (isset($keep[$id]) || $used->fetchColumn()) $hide->execute([$id]); else $del->execute([$id]);
        }
        if ($began) $pdo->commit();
    } catch (Throwable $e) {
        if ($began && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    volunteer_expenses_match_types($pdo, $campaignId);
    return $keys;
}

/** The hint on a row as words: an old fixed code becomes its Bulgarian name. */
function volunteer_expense_hint_label(?string $category): string
{
    $c = trim((string) $category);
    return VOLUNTEER_LEGACY_CATEGORIES[$c][0] ?? $c;
}

/**
 * Give untyped expenses of a campaign (only those of one report, with
 * $reportId) the type whose name matches their hint. Returns how many changed.
 */
function volunteer_expenses_match_types(PDO $pdo, int $campaignId, ?int $reportId = null): int
{
    $byName = [];
    foreach (campaign_expense_types($pdo, $campaignId) as $t) $byName[mb_strtolower($t['label'])] = $t['id'];
    if (!$byName) return 0;
    $sql = "SELECT id, category FROM volunteer_expenses
             WHERE campaign_id = ? AND expense_type_id IS NULL AND category IS NOT NULL AND category <> ''";
    $args = [$campaignId];
    if ($reportId !== null) { $sql .= ' AND report_id = ?'; $args[] = $reportId; }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $set = $pdo->prepare('UPDATE volunteer_expenses SET expense_type_id = ? WHERE id = ? AND expense_type_id IS NULL');
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = $byName[mb_strtolower(volunteer_expense_hint_label($row['category']))] ?? null;
        if ($id === null) continue;
        $set->execute([$id, (int) $row['id']]);
        $n += $set->rowCount();
    }
    return $n;
}
