<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The share of donations an organisation keeps (Админ → Кампании): off unless
 * set, then campaign totals are shown after it and a line under them says why.
 */
#[Group('db')]
#[Group('campaigns')]
final class CampaignRetentionTest extends TestCase
{
    private array $made = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
    }

    protected function tearDown(): void
    {
        if (!$this->made) return;
        foreach ($this->made as $id) {
            get_pdo()->prepare('DELETE FROM orders WHERE campaign_id = ? AND order_number LIKE "TR-%"')->execute([$id]);
            get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
        }
    }

    private function with(string $pct, string $from, callable $fn): mixed
    {
        return with_setting(CAMPAIGN_RETENTION_SETTING, $pct, fn () => with_setting(CAMPAIGN_RETENTION_FROM_SETTING, $from, $fn));
    }

    /** A campaign with paid donations: [amount, created_at]. */
    private function campaign(array ...$paid): array
    {
        $id = campaign_save(['slug' => 'test-ret-' . bin2hex(random_bytes(4)), 'title' => 'Покрив', 'title_en' => 'Roof', 'goal_eur' => 1000, 'status' => 'active']);
        $this->made[] = $id;
        $ins = get_pdo()->prepare("INSERT INTO orders (order_number,type,status,lang,customer_name,customer_email,items,subtotal_eur,shipping_eur,total_eur,payment_method,payment_status,campaign_id,created_at)
                                   VALUES (?, 'donation','confirmed','bg','Т','t@example.test','[]',?,0,?,'card','paid',?,?)");
        foreach ($paid as [$a, $at]) $ins->execute(['TR-' . bin2hex(random_bytes(4)), $a, $a, $id, $at]);
        return campaign_by_id($id);
    }

    public function test_off_by_default_so_totals_are_whole_and_nothing_is_said(): void
    {
        $this->assertFalse((new ReflectionFunction('campaign_retention_pct'))->getNumberOfParameters() > 0);
        $c = $this->campaign([100.0, '2026-07-01 10:00:00']);
        $this->with('', '', function () use ($c): void {
            $this->assertSame(0, campaign_retention_pct(), 'an empty value is off');
            $this->assertSame(100.0, campaign_raised((int) $c['id']));
            $this->assertSame('', campaign_retention_note_html('bg'));
        });
        foreach (['junk', '99', '-5', '10.5'] as $broken) {
            $this->assertSame(0, $this->with($broken, '', fn () => campaign_retention_pct()), $broken);
        }
    }

    public function test_the_share_comes_off_to_the_cent(): void
    {
        $id = (int) $this->campaign([100.0, '2026-07-01 10:00:00'], [33.33, '2020-01-01 10:00:00'])['id'];
        $this->with('10', '', function () use ($id): void {
            $this->assertSame(133.33, campaign_raised_gross($id));
            $this->assertSame(13.33, campaign_kept($id));
            $this->assertSame(120.0, campaign_raised($id), 'without a start date every donation counts');
        });
    }

    public function test_donations_before_the_start_date_count_in_full(): void
    {
        $id = (int) $this->campaign([1000.0, '2026-05-28 12:00:00'], [200.0, '2026-05-31 23:59:59'], [100.0, '2026-06-01 00:00:00'])['id'];
        $this->with('10', '2026-06-01', function () use ($id): void {
            $this->assertSame(10.0, campaign_kept($id), 'only from the 100 € of 1 June');
            $this->assertSame(1290.0, campaign_raised($id));
        });
    }

    public function test_the_note_says_the_percent_and_the_date_in_both_languages(): void
    {
        $c = $this->campaign([500.0, '2026-07-01 10:00:00']);
        $this->with('10', '2026-06-01', function () use ($c): void {
            $bg = campaign_progress_html($c, campaign_raised((int) $c['id']), 'bg');
            $this->assertStringContainsString('aria-valuenow="45"', $bg);
            $this->assertStringContainsString('От 01.06.2026 г. организацията задържа 10% от даренията', $bg);
            $this->assertStringContainsString('Since 01.06.2026 the organisation keeps 10% of donations', campaign_progress_html($c, 450.0, 'en', true));
        });
        $this->with('12', '', fn () => $this->assertStringContainsString('Сумата е след 12%', campaign_retention_note_html('bg')));
    }

    public function test_admin_saves_both_fields_or_neither(): void
    {
        $this->with('10', '2026-06-01', function (): void {
            $r = run_admin_page('admin/campaigns.php', ['action' => 'retention', 'retention_pct' => '12', 'retention_from' => '']);
            $this->assertSame(302, $r['status'], $r['body']);
            $this->assertSame([12, ''], [campaign_retention_pct(), campaign_retention_from()]);

            $r = run_admin_page('admin/campaigns.php', ['action' => 'retention', 'retention_pct' => '75', 'retention_from' => '2026-07-01']);
            $this->assertSame(200, $r['status']);
            $this->assertStringContainsString('id="retention_error" role="alert"', $r['body']);
            $this->assertStringContainsString('value="75"', $r['body'], 'what was typed stays');

            foreach (['2026-02-31', "x' OR 1"] as $bad) {
                $r = run_admin_page('admin/campaigns.php', ['action' => 'retention', 'retention_pct' => '20', 'retention_from' => $bad]);
                $this->assertStringContainsString('id="retention_from_error" role="alert"', $r['body']);
            }
            $this->assertSame([12, ''], [campaign_retention_pct(), campaign_retention_from()], 'nothing saved');
        });
    }

    public function test_admin_refuses_a_forged_request_and_an_author(): void
    {
        $this->with('10', '', function (): void {
            run_admin_page('admin/campaigns.php', ['action' => 'retention', 'retention_pct' => '30'], ['csrf' => false]);
            run_admin_page('admin/campaigns.php', ['action' => 'retention', 'retention_pct' => '30'], ['role' => 'author']);
            $this->assertSame(10, campaign_retention_pct());
        });
    }

    public function test_admin_list_and_form_show_what_is_left_and_what_was_donated(): void
    {
        $c = $this->campaign([100.0, '2026-07-01 10:00:00']);
        $this->with('10', '', function () use ($c): void {
            $r = run_admin_page('admin/campaigns.php', [], ['method' => 'GET']);
            $this->assertStringContainsString('(след 10%)', $r['body']);
            $this->assertStringContainsString('дарени ' . format_eur(100.0), $r['body']);
            $r = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => $c['id']]]);
            $this->assertStringContainsString('организацията задържа ' . format_eur(10.0), $r['body']);
        });
    }
}
