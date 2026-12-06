<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('db')]
#[Group('campaigns')]
final class VolunteerCampaignTagTest extends TestCase
{
    private static array $ids = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
    }

    public static function tearDownAfterClass(): void
    {
        if (!test_db_available()) return;
        foreach (self::$ids as $id) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(string $status = 'active'): int
    {
        $id = campaign_save(['slug' => 'test-vol-' . bin2hex(random_bytes(4)), 'title' => 'Т', 'goal_eur' => 10, 'status' => $status]);
        self::$ids[] = $id;
        return $id;
    }

    public function testCampaignOptionSetsBothColumns(): void
    {
        $id = $this->campaign();
        $this->assertSame(['source' => 'campaign', 'campaign_id' => $id], volunteer_funding_parse("campaign:$id"));
    }

    public function testSwitchingBackToProgramClearsCampaignId(): void
    {
        $this->assertSame(['source' => 'program', 'campaign_id' => null], volunteer_funding_parse('program'));
        $this->assertSame(['source' => null, 'campaign_id' => null], volunteer_funding_parse(''));
    }

    public function testNonexistentCampaignIdRejected(): void
    {
        $this->assertNull(volunteer_funding_parse('campaign:999999999'));
        $this->assertNull(volunteer_funding_parse('campaign:abc'));
        $this->assertNull(volunteer_funding_parse('campaign'));
        $this->assertNull(volunteer_funding_parse('nonsense'));
    }

    public function testDropdownOffersOpenCampaignsAndKeepsTheCurrentOne(): void
    {
        $open = $this->campaign('active');
        $done = $this->campaign('completed');
        $other = $this->campaign('completed');

        $values = array_keys(volunteer_funding_options($done));
        $this->assertContains('program', $values);
        $this->assertContains("campaign:$open", $values);
        $this->assertContains("campaign:$done", $values, 'a row already tagged keeps its campaign');
        $this->assertNotContains("campaign:$other", $values);
        $this->assertSame("campaign:$done", volunteer_funding_value(['funding_source' => 'campaign', 'campaign_id' => $done]));
        $this->assertSame('bazaar', volunteer_funding_value(['funding_source' => 'bazaar', 'campaign_id' => null]));
        $this->assertSame('bazaar', volunteer_report_funding_value([['funding_source' => 'bazaar'], ['funding_source' => 'bazaar']]));
        $this->assertSame('', volunteer_report_funding_value([]));
        $this->assertSame('', volunteer_report_funding_value([['funding_source' => null]]));
        $this->assertNull(volunteer_report_funding_value([['funding_source' => 'bazaar'], ['funding_source' => null]]));
        $this->assertNull(volunteer_report_funding_value([
            ['funding_source' => 'campaign', 'campaign_id' => 1], ['funding_source' => 'campaign', 'campaign_id' => 2]]));
    }

    public function testAdminPageUsesTheHelpers(): void
    {
        $src = (string) file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/admin/volunteer-expenses.php');
        $this->assertStringContainsString('volunteer_funding_parse(', $src);
        $this->assertStringContainsString('volunteer_funding_options(', $src);
        $this->assertStringContainsString('volunteer_report_set_funding(', $src);
    }
}
