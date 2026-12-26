<?php
/**
 * The share of donations the organisation keeps for its running costs
 * (Админ → Кампании → „Процент, който организацията задържа“). Off (0%) unless
 * an admin sets it. With a share set, every campaign total shows what is left
 * for the campaign, and a line under it tells donors why. A start date limits
 * it to donations made since then; without one it covers them all.
 *
 * Money a site adds to a campaign itself (site-extensions 'campaigns') says row
 * by row whether the share applies to it (campaign_extra_rows()).
 */
require_once __DIR__ . '/settings.php';

const CAMPAIGN_RETENTION_SETTING      = 'campaign_retention_pct';
const CAMPAIGN_RETENTION_FROM_SETTING = 'campaign_retention_from';
const CAMPAIGN_RETENTION_MAX          = 50;

/** The share in whole percent; 0 = nothing is kept (also for a broken stored value). */
function campaign_retention_pct(): int
{
    $v = trim((string) setting_get(CAMPAIGN_RETENTION_SETTING, '0'));
    return campaign_retention_error($v) === null ? (int) $v : 0;
}

/** The first day (Y-m-d) whose donations the share is kept from, or '' when it covers them all. */
function campaign_retention_from(): string
{
    $v = trim((string) setting_get(CAMPAIGN_RETENTION_FROM_SETTING, ''));
    return campaign_retention_from_error($v) === null ? $v : '';
}

/** Why this percent can't be saved, in plain words, or null when it can. */
function campaign_retention_error(string $raw): ?string
{
    $raw = trim($raw);
    return !ctype_digit($raw) || strlen($raw) > 3 || (int) $raw > CAMPAIGN_RETENTION_MAX
        ? 'Процентът трябва да е цяло число от 0 до ' . CAMPAIGN_RETENTION_MAX . '.' : null;
}

/** Why this start date can't be saved, in plain words, or null when it can (empty = from the start). */
function campaign_retention_from_error(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    return $d && $d->format('Y-m-d') === $raw ? null : 'Датата не е вярна. Избери я от календара или остави полето празно.';
}

/** Is the share kept from a donation made on $date (Y-m-d, with or without a time)? */
function campaign_retention_applies(string $date): bool
{
    return campaign_retention_pct() > 0 && substr($date, 0, 10) >= campaign_retention_from();
}

/** An amount less the share, to the cent. */
function campaign_net(float $gross, ?int $pct = null): float
{
    return round($gross * (100 - ($pct ?? campaign_retention_pct())) / 100, 2);
}

/**
 * The line under a campaign's total saying the share is taken off, as HTML ('' at 0%).
 * Reworded on the campaign's own page in Edit mode; {pct} and {from} follow the setting.
 * $compact: inside a card, which is one big link, so there it can't be typed.
 */
function campaign_retention_note_html(string $lang, bool $compact = false): string
{
    $pct = campaign_retention_pct();
    if ($pct <= 0) return '';
    $from = campaign_retention_from();
    $vars = ['pct' => (string) $pct, 'from' => $from !== '' ? date('d.m.Y', strtotime($from)) : ''];
    if ($from !== '') {
        $text = $compact
            ? h(t_or('campaigns.kept_note_from', 'От {from} г. организацията задържа {pct}% от даренията за дейността си. Сумата е след тази удръжка.', 'Since {from} the organisation keeps {pct}% of donations for its running costs. This total is after that share.', $lang, $vars))
            : te('campaigns.kept_note_from', 'От {from} г. организацията задържа {pct}% от даренията за дейността си. Сумата е след тази удръжка.', 'Since {from} the organisation keeps {pct}% of donations for its running costs. This total is after that share.', $lang, $vars);
    } else {
        $text = $compact
            ? h(t_or('campaigns.kept_note', 'Сумата е след {pct}%, които организацията задържа за дейността си.', 'This total is after the {pct}% the organisation keeps for its running costs.', $lang, $vars))
            : te('campaigns.kept_note', 'Сумата е след {pct}%, които организацията задържа за дейността си.', 'This total is after the {pct}% the organisation keeps for its running costs.', $lang, $vars);
    }
    return '<p style="margin:.3rem 0 0;font-size:' . ($compact ? '.75rem' : '.85rem') . ';color:var(--text-muted,#5b6770);">' . $text . '</p>';
}

/**
 * Totals of the older single campaign (/campaign/): backers, what they paid,
 * and what is left for the campaign after the share.
 *
 * @return array{funders:int, gross:float, raised:float}
 */
function campaign_pledge_totals(PDO $pdo): array
{
    $rows = $pdo->query("SELECT amount_eur, created_at FROM campaign_pledges WHERE payment_status='paid'")->fetchAll(PDO::FETCH_ASSOC);
    $gross = $shared = 0.0;
    foreach ($rows as $r) {
        $gross += (float) $r['amount_eur'];
        if (campaign_retention_applies((string) $r['created_at'])) $shared += (float) $r['amount_eur'];
    }
    return ['funders' => count($rows), 'gross' => round($gross, 2), 'raised' => round($gross - $shared + campaign_net($shared), 2)];
}
