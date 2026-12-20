<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('db')]
#[Group('campaigns')]
final class CampaignsDbTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static array $campaign_ids  = [];
    private static array $order_ids     = [];
    private static array $volunteer_ids = [];

    public static function setUpBeforeClass(): void
    {
        if (!test_db_available()) return;
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteers.php';
        self::$pdo = get_pdo();
    }

    protected function setUp(): void
    {
        if (!test_db_available()) {
            $this->markTestSkipped('No DB configured (db.config.php missing or unreachable).');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pdo) return;
        $pdo = self::$pdo;
        foreach (self::$order_ids as $id) {
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
        foreach (self::$volunteer_ids as $vid) {
            $pdo->prepare('DELETE e FROM volunteer_expenses e JOIN volunteer_reports r ON r.id = e.report_id WHERE r.volunteer_id = ?')->execute([$vid]);
            $pdo->prepare('DELETE FROM volunteer_reports WHERE volunteer_id = ?')->execute([$vid]);
            $pdo->prepare('DELETE FROM volunteer_cases WHERE volunteer_id = ?')->execute([$vid]);
            $pdo->prepare('DELETE FROM volunteers WHERE id = ?')->execute([$vid]);
        }
        foreach (self::$campaign_ids as $id) {
            $pdo->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function makeCampaign(array $over = []): int
    {
        $id = campaign_save(array_merge([
            'slug'     => 'test-camp-' . bin2hex(random_bytes(4)),
            'title'    => 'Тестова кампания',
            'title_en' => 'Test campaign',
            'text'     => '<p>Текст</p>',
            'text_en'  => '<p>Text</p>',
            'image'    => '',
            'goal_eur' => 3000,
            'end_date' => null,
            'status'   => 'active',
        ], $over));
        self::$campaign_ids[] = $id;
        return $id;
    }

    private function makeOrder(?int $campaignId, float $total, string $payment = 'paid', string $type = 'donation'): int
    {
        self::$pdo->prepare(
            "INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,
                                 subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id)
             VALUES (?,?,'confirmed','bg','Тест','t@example.test','[]',?,0,?,'card',?,?)"
        )->execute(['TC-' . bin2hex(random_bytes(5)), $type, $total, $total, $payment, $campaignId]);
        $id = (int) self::$pdo->lastInsertId();
        self::$order_ids[] = $id;
        return $id;
    }

    /** One volunteer report with one expense row; returns the expense id. */
    private function makeVolunteerExpense(?int $campaignId, string $reportStatus, float $amount, string $description): int
    {
        $pdo = self::$pdo;
        $v = volunteer_create($pdo, 'Мария Доброволец', 'vol-' . bin2hex(random_bytes(3)) . '@example.test', '');
        self::$volunteer_ids[] = $v['id'];
        $pdo->prepare('INSERT INTO volunteer_cases (display_name, volunteer_id) VALUES (?, ?)')->execute(['Иван', $v['id']]);
        $caseId = (int) $pdo->lastInsertId();
        $number = 900000 + random_int(1, 99999);
        $pdo->prepare('INSERT INTO volunteer_reports (number, volunteer_id, case_id, status) VALUES (?, ?, ?, ?)')
            ->execute([$number, $v['id'], $caseId, $reportStatus]);
        $reportId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO volunteer_expenses (report_id, photo_path, expense_date, amount, category, description, receipt_ref,
                                             read_status, funding_source, campaign_id)
             VALUES (?, 'volunteers/secret.jpg', '2026-11-20', ?, 'transport', ?, 'R-77', 'edited', 'campaign', ?)"
        )->execute([$reportId, $amount, $description, $campaignId]);
        return (int) $pdo->lastInsertId();
    }

    // ── tests ────────────────────────────────────────────────────────────────

    public function testRaisedCountsOnlyPaidOrdersOfThatCampaign(): void
    {
        $a = $this->makeCampaign();
        $b = $this->makeCampaign();
        $this->makeOrder($a, 100.0);
        $this->makeOrder($a, 25.5);
        $this->makeOrder($a, 999.0, 'pending');
        $this->makeOrder($b, 40.0);
        $this->makeOrder(null, 70.0);

        $this->assertSame(125.5, campaign_raised($a));
        $this->assertSame(40.0, campaign_raised($b));
    }

    /** A paid (or not) order whose items carry one donation line per campaign; orders.campaign_id as given. */
    private function makeLinesOrder(array $lines, ?int $orderCampaign = null, string $payment = 'paid'): int
    {
        $items = [];
        foreach ($lines as [$cid, $amount]) {
            $items[] = ['type' => 'donation', 'amount_eur' => $amount, 'recipient' => 'foundation'] + ($cid !== null ? ['campaign_id' => $cid] : []);
        }
        $total = array_sum(array_column($lines, 1));
        self::$pdo->prepare(
            "INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,
                                 subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id)
             VALUES (?,'donation','confirmed','bg','Тест','t@example.test',?,?,0,?,'card',?,?)"
        )->execute(['TC-' . bin2hex(random_bytes(5)), json_encode($items), $total, $total, $payment, $orderCampaign]);
        $id = (int) self::$pdo->lastInsertId();
        self::$order_ids[] = $id;
        return $id;
    }

    public function testOnePaymentForSeveralCampaignsCountsPerLine(): void
    {
        $a = $this->makeCampaign();
        $b = $this->makeCampaign();
        $this->makeLinesOrder([[$a, 30.0], [$b, 20.0]]);            // one payment, two campaigns
        $this->makeLinesOrder([[$a, 5.0], [null, 7.0]]);             // a campaign and general support
        $this->makeLinesOrder([[$b, 100.0]], $b);                    // one campaign: orders.campaign_id set too
        $this->makeLinesOrder([[$a, 999.0], [$b, 999.0]], null, 'pending');
        $this->makeOrder($a, 11.0);                                  // an older order: no line names a campaign

        $this->assertSame(46.0, campaign_raised($a));
        $this->assertSame(120.0, campaign_raised($b));
        $this->assertNull(campaign_delete_blocker($this->makeCampaign()));
        $c = $this->makeCampaign();
        $this->makeLinesOrder([[$a, 1.0], [$c, 2.0]], null, 'pending');
        $this->assertNotNull(campaign_delete_blocker($c), 'a line for it, even unpaid, keeps it from being deleted');
    }

    public function testCampaignOneNeverCountsALineOfCampaignTwelve(): void
    {
        $order = ['campaign_id' => null, 'total_eur' => 60, 'items' => json_encode([
            ['type' => 'donation', 'amount_eur' => 50, 'campaign_id' => 12],
            ['type' => 'donation', 'amount_eur' => 10, 'campaign_id' => 112],
        ])];
        $this->assertNull(order_campaign_share($order, 1));
        $this->assertSame(50.0, order_campaign_share($order, 12));
        $this->assertSame(10.0, order_campaign_share($order, 112));
        // A line that names a campaign wins over orders.campaign_id; without one, the whole total counts.
        $this->assertNull(order_campaign_share(['campaign_id' => 1] + $order, 1));
        $this->assertSame(60.0, order_campaign_share(['campaign_id' => 1, 'total_eur' => 60, 'items' => '[]'], 1));
        $this->assertSame(60.0, order_campaign_share(['campaign_id' => 1, 'total_eur' => 60, 'items' => 'not json'], 1));
        $this->assertNull(order_campaign_share(['campaign_id' => null, 'total_eur' => 60,
            'items' => json_encode([['type' => 'product', 'campaign_id' => 1, 'subtotal_eur' => 60]])], 1), 'only donation lines count');
    }

    public function testNoFalseMatchBetweenNeighbouringIdsInTheDatabase(): void
    {
        $a  = $this->makeCampaign();
        // A line for campaign "<a>0" / "<a>1"… would match a LIKE on "<a>"; it must not be counted.
        $this->makeLinesOrder([[(int) ($a . '0'), 40.0], [(int) ($a . '1'), 3.0]]);
        $this->makeLinesOrder([[$a, 2.5]]);
        $this->assertSame(2.5, campaign_raised($a));
    }

    public function testPledgeOrderCountedOnce(): void
    {
        $c = $this->makeCampaign();
        $this->makeOrder($c, 50.0, 'paid', 'pledge');
        $this->makeOrder($c, 20.0, 'paid', 'donation');
        $this->assertSame(70.0, campaign_raised($c));
    }

    public function testProgressCappedAt100(): void
    {
        $this->assertSame(100, campaign_progress_pct(3400, 3000));
        $this->assertSame(0, campaign_progress_pct(0, 3000));
        $this->assertSame(50, campaign_progress_pct(1500, 3000));
        $this->assertSame(0, campaign_progress_pct(10, 0));
    }

    public function testPastEndDateIsNotOpen(): void
    {
        $this->assertFalse(campaign_is_open(['status' => 'active', 'end_date' => '2020-01-01']));
        $this->assertTrue(campaign_is_open(['status' => 'active', 'end_date' => date('Y-m-d')]));
        $this->assertTrue(campaign_is_open(['status' => 'active', 'end_date' => null]));
        $this->assertFalse(campaign_is_open(['status' => 'completed', 'end_date' => null]));
        $this->assertFalse(campaign_is_open(['status' => 'draft', 'end_date' => null]));
    }

    public function testPublicExpensesHidePrivateFieldsAndUnreimbursed(): void
    {
        $c = $this->makeCampaign();
        $this->makeVolunteerExpense($c, 'reimbursed', 12.40, 'такси за Иван');
        $this->makeVolunteerExpense($c, 'submitted', 99.00, 'още не е платено');
        campaign_expenses_replace($c, [
            ['date' => '2026-11-25', 'label' => 'Наем на зала', 'label_en' => 'Hall rent', 'amount' => 150],
        ]);

        $rows = campaign_public_expenses($c);

        $this->assertCount(2, $rows);
        $this->assertSame(['date' => '2026-11-20', 'label_bg' => 'транспорт', 'label_en' => 'transport', 'amount' => 12.4], $rows[0]);
        $this->assertSame(['date' => '2026-11-25', 'label_bg' => 'Наем на зала', 'label_en' => 'Hall rent', 'amount' => 150.0], $rows[1]);
        $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
        foreach (['Иван', 'Мария', 'secret.jpg', 'R-77', 'още не е платено'] as $private) {
            $this->assertStringNotContainsString($private, $flat);
        }
    }

    public function testSaveRejectsBadSlugAndDuplicate(): void
    {
        $id = $this->makeCampaign(['slug' => 'test-dup-' . bin2hex(random_bytes(3))]);
        $slug = campaign_by_id($id)['slug'];

        try {
            $this->makeCampaign(['slug' => 'Bad Slug!']);
            $this->fail('bad slug accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        try {
            $this->makeCampaign(['slug' => $slug]);
            $this->fail('duplicate slug accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        try {
            $this->makeCampaign(['goal_eur' => 0]);
            $this->fail('zero goal accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        // Re-saving the same campaign under its own slug is fine.
        $this->assertSame($id, campaign_save(array_merge(campaign_by_id($id), ['title' => 'Ново']), $id));
        $this->assertSame('Ново', campaign_by_slug($slug)['title']);
    }

    public function testEmptyCampaignHasNoExpensesAndZeroRaised(): void
    {
        $c = $this->makeCampaign();
        $this->assertSame([], campaign_public_expenses($c));
        $this->assertSame(0.0, campaign_raised($c));
    }

    public function testAllListsOpenFirst(): void
    {
        $done = $this->makeCampaign(['status' => 'completed']);
        $open = $this->makeCampaign(['status' => 'active']);
        $ids = array_map(fn($c) => (int) $c['id'], campaigns_all());
        $this->assertLessThan(array_search($done, $ids, true), array_search($open, $ids, true));
        $this->assertNotContains($open, array_map(fn($c) => (int) $c['id'], campaigns_all('completed')));
    }

    public function testLegacyPlaceholderFilledFromEncryptedSettings(): void
    {
        $keys = ['campaign_title', 'campaign_title_en', 'campaign_target_eur', 'campaign_active', 'campaign_description', 'campaign_description_en'];
        $saved = [];
        foreach ($keys as $k) $saved[$k] = setting_is_set($k) ? setting_get($k) : null;
        $slug = 'test-legacy-' . bin2hex(random_bytes(3));
        self::$pdo->prepare("INSERT INTO campaigns (slug,title,text,text_en,goal_eur,status) VALUES (?, '', '', '', 5000, 'completed')")
            ->execute([$slug]);
        self::$campaign_ids[] = (int) self::$pdo->lastInsertId();
        try {
            setting_set('campaign_title', 'Помогни на Лафетки');
            setting_set('campaign_title_en', 'Help Lafetki');
            setting_set('campaign_target_eur', '4200');
            setting_set('campaign_active', '1');
            setting_set('campaign_description', '<p>Стар текст</p>');
            setting_set('campaign_description_en', '<p>Old text</p>');

            campaign_fill_legacy($slug);

            $c = campaign_by_slug($slug);
            $this->assertSame('Помогни на Лафетки', $c['title']);
            $this->assertSame('Help Lafetki', $c['title_en']);
            $this->assertSame(4200.0, (float) $c['goal_eur']);
            $this->assertSame('completed', $c['status'], 'the old campaign keeps its own page; here it is history only');
            $this->assertSame('<p>Стар текст</p>', $c['text']);
            $this->assertSame('<p>Old text</p>', $c['text_en']);

            // Once filled, an admin's later edits are never overwritten.
            setting_set('campaign_title', 'Друго');
            campaign_fill_legacy($slug);
            $this->assertSame('Помогни на Лафетки', campaign_by_slug($slug)['title']);
        } finally {
            foreach ($saved as $k => $v) {
                if ($v === null) setting_delete($k); else setting_set($k, $v);
            }
        }
    }

    /** Run $fn with the old campaign's budget settings set, restoring them afterwards. */
    private function withLegacyBudget(array $settings, callable $fn): void
    {
        $keys  = ['campaign_budget', 'campaign_end_date', 'campaign_budget_copied'];
        $saved = [];
        foreach ($keys as $k) $saved[$k] = setting_is_set($k) ? setting_get($k) : null;
        try {
            foreach ($keys as $k) {
                if (array_key_exists($k, $settings)) setting_set($k, $settings[$k]); else setting_delete($k);
            }
            $fn();
        } finally {
            foreach ($saved as $k => $v) {
                if ($v === null) setting_delete($k); else setting_set($k, $v);
            }
        }
    }

    private function legacyBudgetJson(): string
    {
        return json_encode([
            ['label' => 'Печат на нова серия', 'label_en' => 'Printing a new series', 'amount_eur' => 820.5, 'paid' => true],
            ['label' => 'Регистрация на търговска марка', 'label_en' => '', 'amount_eur' => 300, 'paid' => true],
            ['label' => 'Видео', 'label_en' => 'Video', 'amount_eur' => 500, 'paid' => false],
            ['label' => '', 'label_en' => '', 'amount_eur' => 10, 'paid' => true],
        ], JSON_UNESCAPED_UNICODE);
    }

    private function handTypedExpenses(int $campaignId): array
    {
        $st = self::$pdo->prepare('SELECT expense_date, label, label_en, amount FROM campaign_expenses WHERE campaign_id = ? ORDER BY id');
        $st->execute([$campaignId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testOldBudgetPaidRowsBecomeExpensesDatedAtTheEndDate(): void
    {
        $c    = $this->makeCampaign(['status' => 'completed']);
        $slug = campaign_by_id($c)['slug'];
        $this->withLegacyBudget(['campaign_budget' => $this->legacyBudgetJson(), 'campaign_end_date' => '2026-03-31'], function () use ($c, $slug) {
            campaign_copy_legacy_budget($slug);

            $rows = $this->handTypedExpenses($c);
            $this->assertCount(2, $rows, 'only paid rows with a label are expenses');
            $this->assertSame(['2026-03-31', 'Печат на нова серия', 'Printing a new series', 820.5],
                [$rows[0]['expense_date'], $rows[0]['label'], $rows[0]['label_en'], (float) $rows[0]['amount']]);
            $this->assertSame('Регистрация на търговска марка', $rows[1]['label']);
            $this->assertCount(2, campaign_public_expenses($c));

            // Copied once: running again (every page load) adds nothing.
            campaign_copy_legacy_budget($slug);
            $this->assertCount(2, $this->handTypedExpenses($c));

            // Nor does it come back after the admin removes the rows.
            campaign_expenses_replace($c, []);
            campaign_copy_legacy_budget($slug);
            $this->assertCount(0, $this->handTypedExpenses($c));
        });
    }

    public function testOldBudgetNotCopiedOverExpensesAlreadyTyped(): void
    {
        $c    = $this->makeCampaign(['status' => 'completed']);
        $slug = campaign_by_id($c)['slug'];
        campaign_expenses_replace($c, [['date' => '2026-01-05', 'label' => 'Вече въведен', 'label_en' => '', 'amount' => '12']]);
        $this->withLegacyBudget(['campaign_budget' => $this->legacyBudgetJson(), 'campaign_end_date' => '2026-03-31'], function () use ($c, $slug) {
            campaign_copy_legacy_budget($slug);
            $rows = $this->handTypedExpenses($c);
            $this->assertCount(1, $rows);
            $this->assertSame('Вече въведен', $rows[0]['label']);
        });
    }

    public function testOldBudgetWithoutEndDateUsesTheCampaignsCreationDate(): void
    {
        $c    = $this->makeCampaign(['status' => 'completed']);
        $row  = campaign_by_id($c);
        $this->withLegacyBudget(['campaign_budget' => $this->legacyBudgetJson()], function () use ($c, $row) {
            campaign_copy_legacy_budget($row['slug']);
            $rows = $this->handTypedExpenses($c);
            $this->assertCount(2, $rows);
            $this->assertSame(substr((string) $row['created_at'], 0, 10), $rows[0]['expense_date']);
        });
    }

    public function testOldBudgetCopyNeverThrows(): void
    {
        $this->withLegacyBudget(['campaign_budget' => '{not json'], function () {
            campaign_copy_legacy_budget('no-such-campaign-' . bin2hex(random_bytes(3)));
            $c = $this->makeCampaign(['status' => 'completed']);
            campaign_copy_legacy_budget(campaign_by_id($c)['slug']);
            $this->assertCount(0, $this->handTypedExpenses($c));
        });
    }

    public function testDeleteBlockedByTaggedVolunteerExpense(): void
    {
        $c = $this->makeCampaign();
        $this->assertNull(campaign_delete_blocker($c));
        $this->makeVolunteerExpense($c, 'submitted', 5.0, 'x');
        $this->assertStringContainsString('разходи на доброволци', (string) campaign_delete_blocker($c));
    }

    public function testLegacyFillNeverThrows(): void
    {
        $saved = setting_is_set('campaign_target_eur') ? setting_get('campaign_target_eur') : null;
        $slug = 'test-legacy-' . bin2hex(random_bytes(3));
        self::$pdo->prepare("INSERT INTO campaigns (slug,title,text,text_en,goal_eur,status) VALUES (?, '', '', '', 5000, 'completed')")->execute([$slug]);
        self::$campaign_ids[] = (int) self::$pdo->lastInsertId();
        try {
            setting_set('campaign_target_eur', '99999999999999999');
            campaign_fill_legacy($slug);   // must not throw: it runs on every page that lists campaigns
            $this->assertNotSame('', campaign_by_slug($slug)['title']);
        } finally {
            if ($saved === null) setting_delete('campaign_target_eur'); else setting_set('campaign_target_eur', $saved);
        }
    }

    public function testNewPledgeOrderIsTaggedToTheOldCampaign(): void
    {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/pledge_documents.php';
        $legacy = campaign_by_slug(CAMPAIGN_LEGACY_SLUG);
        if (!$legacy) $this->markTestSkipped('This site never had the old single campaign.');
        $num = 'CP-T' . bin2hex(random_bytes(4));
        $id = pledge_ensure_order_row(self::$pdo, ['pledge_number' => $num, 'name' => 'Т', 'email' => 't@example.test', 'amount_eur' => 10, 'created_at' => date('Y-m-d H:i:s')]);
        self::$order_ids[] = $id;
        $st = self::$pdo->prepare('SELECT campaign_id FROM orders WHERE id = ?');
        $st->execute([$id]);
        $this->assertSame((int) $legacy['id'], (int) $st->fetchColumn());
    }

    public function testSaveRejectsImpossibleDatesAndHugeAmounts(): void
    {
        foreach ([['end_date' => '2026-02-31'], ['goal_eur' => 1e12], ['goal_eur' => INF], ['goal_eur' => NAN]] as $bad) {
            try {
                $this->makeCampaign($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testExpenseRowsAreCheckedNotSilentlyDropped(): void
    {
        $this->assertSame([], campaign_expenses_clean([['date' => '', 'label' => '', 'label_en' => '', 'amount' => '']]), 'empty rows are left out');
        foreach ([
            ['date' => '2026-02-31', 'label' => 'Х', 'amount' => '5'],
            ['date' => '2026-11-01', 'label' => '', 'amount' => '5'],
            ['date' => '2026-11-01', 'label' => 'Х', 'amount' => '0'],
            ['date' => '2026-11-01', 'label' => 'Х', 'amount' => '1e9'],
            ['date' => '', 'label' => 'Х', 'amount' => '5'],
        ] as $bad) {
            try {
                campaign_expenses_clean([$bad]);
                $this->fail('accepted ' . json_encode($bad, JSON_UNESCAPED_UNICODE));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('ред 1', $e->getMessage());
            }
        }
    }

    public function testTaggedRowKeepsItsCampaignWhenTheModuleIsOff(): void
    {
        $done = $this->makeCampaign(['status' => 'completed']);
        $this->assertArrayHasKey("campaign:$done", volunteer_funding_options($done, false));
        $this->assertArrayNotHasKey("campaign:$done", volunteer_funding_options(null, false));
        $open = $this->makeCampaign(['status' => 'active']);
        $this->assertArrayNotHasKey("campaign:$open", volunteer_funding_options(null, false), 'module off: no new campaign tags offered');
        $this->assertArrayHasKey("campaign:$open", volunteer_funding_options(null, true));
    }

    public function testCompactBarIsHiddenFromScreenReaders(): void
    {
        $c = ['goal_eur' => 100];
        $compact = campaign_progress_html($c, 50, 'bg', true);
        $this->assertStringNotContainsString('role="progressbar"', $compact);
        $this->assertStringContainsString('aria-hidden="true"', $compact);
        $this->assertStringContainsString('role="progressbar"', campaign_progress_html($c, 50, 'bg'));
    }
}
