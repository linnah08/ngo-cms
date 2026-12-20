<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/** Each campaign's own expense types (includes/campaign_expense_types.php) and where volunteer expenses use them. */
#[Group('db')]
#[Group('campaigns')]
final class CampaignExpenseTypesTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static ?string $key_before = null;
    private array $campaigns  = [];
    private array $volunteers = [];

    public static function setUpBeforeClass(): void
    {
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_receipts.php';
        require_once dirname(__DIR__) . '/Volunteers/volunteers_test_helpers.php';
        self::$pdo = get_pdo();
        self::$key_before = setting_is_set('claude_api_key') ? setting_get('claude_api_key') : null;
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        if (self::$key_before === null) setting_delete('claude_api_key');
        else setting_set('claude_api_key', self::$key_before);
    }

    protected function setUp(): void
    {
        if (!self::$pdo) $this->markTestSkipped('No DB configured.');
    }

    protected function tearDown(): void
    {
        if (!self::$pdo) return;
        volunteers_test_cleanup(self::$pdo, $this->volunteers);
        foreach ($this->campaigns as $id) self::$pdo->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(array $types = []): int
    {
        $id = campaign_save(['slug' => 'test-types-' . bin2hex(random_bytes(4)), 'title' => 'Видове тест', 'goal_eur' => 100, 'status' => 'active']);
        $this->campaigns[] = $id;
        if ($types) campaign_expense_types_save(self::$pdo, $id, array_map(fn($l) => ['label' => $l, 'label_en' => ''], $types));
        return $id;
    }

    /** @return array<string,int> label => id */
    private function ids(int $cid, bool $withRemoved = false): array
    {
        return array_column(campaign_expense_types(self::$pdo, $cid, $withRemoved), 'id', 'label');
    }

    /** A report with one row per hint (category), all paid from $campaignId (or nothing). @return array{report:int, rows:int[]} */
    private function report(array $hints, ?int $campaignId = null): array
    {
        $v = volunteer_create(self::$pdo, 'Видове Тест', 't' . bin2hex(random_bytes(3)) . '@test.local', '');
        $this->volunteers[] = $v['id'];
        $r = volunteer_report_create(self::$pdo, $v['id'], volunteer_case_create(self::$pdo, 'Иван', $v['id']));
        $ins = self::$pdo->prepare("INSERT INTO volunteer_expenses (report_id, photo_path, amount, category, read_status, funding_source, campaign_id)
                                    VALUES (?, 'x', 5, ?, 'read', ?, ?)");
        $rows = [];
        foreach ($hints as $h) {
            $ins->execute([$r['id'], $h, $campaignId ? 'campaign' : null, $campaignId]);
            $rows[] = (int) self::$pdo->lastInsertId();
        }
        if ($campaignId && $hints) volunteer_expenses_match_types(self::$pdo, $campaignId, $r['id']);   // as the reader and the source dropdown do
        return ['report' => $r['id'], 'rows' => $rows];
    }

    private function typeOf(int $rowId): ?int
    {
        $v = self::$pdo->query('SELECT expense_type_id FROM volunteer_expenses WHERE id = ' . $rowId)->fetchColumn();
        return $v === null ? null : (int) $v;
    }

    // ── the list ─────────────────────────────────────────────────────────────

    public function test_a_new_campaign_has_no_types(): void
    {
        $this->assertSame([], campaign_expense_types(self::$pdo, $this->campaign()));
    }

    public function test_clean_drops_empty_rows_and_rejects_bad_ones(): void
    {
        $this->assertSame([['id' => 0, 'key' => '', 'label' => 'лична карта', 'label_en' => 'ID card']],
            campaign_expense_types_clean([['label' => '  лична   карта ', 'label_en' => 'ID card'], ['label' => '', 'label_en' => '']]));
        foreach ([
            [['label' => '', 'label_en' => 'fine']],
            [['label' => 'Глоба'], ['label' => 'глоба']],
            [['label' => str_repeat('я', CAMPAIGN_EXPENSE_TYPE_MAX + 1)]],
        ] as $rows) {
            try {
                campaign_expense_types_clean($rows);
                $this->fail('accepted ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('ред', $e->getMessage());
            }
        }
    }

    public function test_save_renames_reorders_and_adds_keeping_ids(): void
    {
        $cid = $this->campaign(['такса', 'храна']);
        $ids = $this->ids($cid);
        campaign_expense_types_save(self::$pdo, $cid, [
            ['id' => $ids['храна'], 'label' => 'храна и вода', 'label_en' => 'food'],
            ['id' => $ids['такса'], 'label' => 'такса', 'label_en' => 'fee'],
            ['id' => 0, 'label' => 'глоба', 'label_en' => 'fine'],
        ]);
        $now = campaign_expense_types(self::$pdo, $cid);
        $this->assertSame(['храна и вода', 'такса', 'глоба'], array_column($now, 'label'));
        $this->assertSame($ids['храна'], $now[0]['id']);
        $this->assertSame($ids['такса'], $now[1]['id']);
    }

    public function test_an_id_from_another_campaign_is_not_taken_over(): void
    {
        $other = $this->campaign(['чужд']);
        $cid   = $this->campaign();
        campaign_expense_types_save(self::$pdo, $cid, [['id' => $this->ids($other)['чужд'], 'label' => 'мой', 'label_en' => '']]);
        $this->assertSame(['чужд'], array_keys($this->ids($other)));
        $this->assertSame(['мой'], array_keys($this->ids($cid)));
    }

    public function test_removing_a_used_type_hides_it_and_an_unused_one_goes(): void
    {
        $cid = $this->campaign(['транспорт', 'храна']);
        $ids = $this->ids($cid);
        $r = $this->report(['транспорт'], $cid);
        $this->assertSame($ids['транспорт'], $this->typeOf($r['rows'][0]));

        campaign_expense_types_save(self::$pdo, $cid, []);
        $this->assertSame([], campaign_expense_types(self::$pdo, $cid), 'nothing left to pick');
        $this->assertSame(['транспорт'], array_keys($this->ids($cid, true)), 'the used one is only hidden');
        $this->assertSame($ids['транспорт'], $this->typeOf($r['rows'][0]), 'the expense keeps its type');
        $this->assertFalse(campaign_expense_type_is_active(self::$pdo, $ids['транспорт'], $cid));
    }

    public function test_adding_types_picks_them_for_waiting_expenses(): void
    {
        $cid = $this->campaign();
        $r = $this->report(['глоба', 'transport', 'кафе'], $cid);   // 'transport': an old fixed code
        campaign_expense_types_save(self::$pdo, $cid, [['label' => 'Глоба', 'label_en' => 'fine'], ['label' => 'транспорт', 'label_en' => '']]);
        $ids = $this->ids($cid);
        $this->assertSame($ids['Глоба'], $this->typeOf($r['rows'][0]), 'matched without regard to case');
        $this->assertSame($ids['транспорт'], $this->typeOf($r['rows'][1]), 'an old code matches its Bulgarian name');
        $this->assertNull($this->typeOf($r['rows'][2]), 'no matching type: the admin picks one');
    }

    // ── the source of a report ───────────────────────────────────────────────

    public function test_moving_a_report_to_another_campaign_swaps_its_types(): void
    {
        $a = $this->campaign(['храна']);
        $b = $this->campaign(['храна', 'глоба']);
        $r = $this->report(['храна', 'кафе'], $a);
        $this->assertSame($this->ids($a)['храна'], $this->typeOf($r['rows'][0]));

        volunteer_report_set_funding(self::$pdo, $r['report'], ['source' => 'campaign', 'campaign_id' => $b]);
        $this->assertSame($this->ids($b)['храна'], $this->typeOf($r['rows'][0]), 'the new campaign\'s type with the same name');
        $this->assertNull($this->typeOf($r['rows'][1]));

        volunteer_report_set_funding(self::$pdo, $r['report'], ['source' => 'bazaar', 'campaign_id' => null]);
        $this->assertNull($this->typeOf($r['rows'][0]), 'bazaar money has no expense types');
    }

    // ── reimbursing ──────────────────────────────────────────────────────────

    public function test_a_campaign_row_without_a_type_holds_back_reimbursing(): void
    {
        $cid = $this->campaign(['храна']);
        $r = $this->report(['кафе'], $cid);
        $plain = $this->report(['кафе']);   // program money: no type needed
        $incomplete = volunteer_reports_incomplete(self::$pdo, [$r['report'], $plain['report']]);
        $this->assertCount(1, $incomplete);
        $this->assertSame(1, volunteer_reports_mark_reimbursed(self::$pdo, [$r['report'], $plain['report']], 0, false));
        $this->assertSame('submitted', self::$pdo->query('SELECT status FROM volunteer_reports WHERE id = ' . $r['report'])->fetchColumn());

        self::$pdo->exec('UPDATE volunteer_expenses SET expense_type_id = ' . $this->ids($cid)['храна'] . ' WHERE id = ' . $r['rows'][0]);
        $this->assertSame(1, volunteer_reports_mark_reimbursed(self::$pdo, [$r['report']], 0, false));
    }

    // ── the public expense list ──────────────────────────────────────────────

    public function test_public_list_names_the_type_in_both_languages(): void
    {
        $cid = $this->campaign();
        campaign_expense_types_save(self::$pdo, $cid, [['label' => 'лична карта', 'label_en' => 'ID card'], ['label' => 'глоба', 'label_en' => '']]);
        $r = $this->report(['лична карта', 'глоба', 'food'], $cid);
        self::$pdo->exec("UPDATE volunteer_expenses SET expense_type_id = NULL, category = 'food' WHERE id = " . $r['rows'][2]);
        self::$pdo->exec("UPDATE volunteer_reports SET status = 'reimbursed' WHERE id = " . $r['report']);

        $rows = campaign_public_expenses($cid);
        $labels = array_map(fn($x) => $x['label_bg'] . '/' . $x['label_en'], $rows);
        sort($labels);
        $this->assertSame(['глоба/глоба', 'лична карта/ID card', 'храна/food'], $labels,
            'no EN name: the BG one; no type (an old row): the old fixed name');
    }

    // ── the receipt reader ───────────────────────────────────────────────────

    public function test_reader_picks_the_type_when_the_campaign_is_known(): void
    {
        setting_set('claude_api_key', 'test-key');
        $cid = $this->campaign(['лична карта', 'глоба']);
        $r = $this->report([], $cid);
        self::$pdo->prepare("INSERT INTO volunteer_expenses (report_id, photo_path, read_status, funding_source, campaign_id) VALUES (?, ?, 'pending', 'campaign', ?)")
            ->execute([$r['report'], $this->photo(), $cid]);
        $id = (int) self::$pdo->lastInsertId();

        $prompt = '';
        $http = function (array $payload) use (&$prompt): string {
            $prompt = $payload['system'];
            return json_encode(['content' => [['type' => 'text', 'text' =>
                '[{"date":"2026-11-29","amount":20,"category":"глоба","description":"глоба"},{"date":"2026-11-29","amount":5,"category":"лична карта","description":"снимка"}]']]]);
        };
        $this->assertSame('read', volunteer_receipt_read(self::$pdo, $id, $http));
        $this->assertStringContainsString('"лична карта", "глоба"', $prompt);
        $rows = self::$pdo->query('SELECT expense_type_id, campaign_id FROM volunteer_expenses WHERE report_id = ' . $r['report'] . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $ids = $this->ids($cid);
        $this->assertSame([$ids['глоба'], $ids['лична карта']], array_map(fn($x) => (int) $x['expense_type_id'], $rows));
        $this->assertSame([$cid, $cid], array_map(fn($x) => (int) $x['campaign_id'], $rows), 'the second receipt on the photo is paid from the same campaign');
    }

    private function photo(): string
    {
        $rel = 'documents/volunteer_receipts/' . date('Y') . '/' . bin2hex(random_bytes(16)) . '.png';
        $abs = $_SERVER['DOCUMENT_ROOT'] . '/' . $rel;
        @mkdir(dirname($abs), 0775, true);
        $im = imagecreatetruecolor(4, 4);
        imagepng($im, $abs);
        register_shutdown_function(fn() => @unlink($abs));
        return $rel;
    }
}
