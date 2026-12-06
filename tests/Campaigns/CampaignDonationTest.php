<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('db')]
#[Group('campaigns')]
final class CampaignDonationTest extends TestCase
{
    private static array $ids = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign', 'donations');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
    }

    public static function tearDownAfterClass(): void
    {
        if (!test_db_available()) return;
        foreach (self::$ids as $id) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(string $status, ?string $end = null): array
    {
        $id = campaign_save([
            'slug' => 'test-don-' . bin2hex(random_bytes(4)), 'title' => 'За покрив', 'title_en' => 'For a roof',
            'goal_eur' => 1000, 'status' => $status, 'end_date' => $end,
        ]);
        self::$ids[] = $id;
        return campaign_by_id($id);
    }

    public function testNoCampaignAsked(): void
    {
        $this->assertSame(['campaign' => null, 'notice' => ''], donation_campaign_from_request([], 'bg'));
    }

    public function testOpenSlugTagsOrder(): void
    {
        $c = $this->campaign('active');
        $pick = donation_campaign_from_request(['campaign' => $c['slug']], 'bg');
        $this->assertSame((int) $c['id'], (int) $pick['campaign']['id']);
        $this->assertSame('', $pick['notice']);
    }

    public function testCompletedSlugReturnsNullWithNotice(): void
    {
        foreach ([$this->campaign('completed'), $this->campaign('active', '2020-01-01'), $this->campaign('draft')] as $c) {
            $pick = donation_campaign_from_request(['campaign' => $c['slug']], 'bg');
            $this->assertNull($pick['campaign']);
            $this->assertStringContainsString('вече е приключила', $pick['notice']);
        }
        $en = donation_campaign_from_request(['campaign' => $this->campaign('completed')['slug']], 'en');
        $this->assertStringContainsString('This campaign has ended', $en['notice']);
    }

    public function testUnknownSlugReturnsNullWithNotice(): void
    {
        $pick = donation_campaign_from_request(['campaign' => 'no-such-campaign-xyz'], 'bg');
        $this->assertNull($pick['campaign']);
        $this->assertNotSame('', $pick['notice']);
    }

    public function testForgedCampaignIdIgnored(): void
    {
        $c = $this->campaign('completed');
        $pick = donation_campaign_from_request(['campaign_id' => (string) $c['id'], 'campaign' => ['x']], 'bg');
        $this->assertSame(['campaign' => null, 'notice' => ''], $pick);
    }

    public function testCheckoutStoresCampaignId(): void
    {
        $src = (string) file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/donation/checkout.php');
        $this->assertStringContainsString('donation_campaign_from_request($_POST', $src);
        $this->assertMatchesRegularExpression('/invoice_data,consents,campaign_id\)/', $src);
    }

    private function renderForm(string $slug): string
    {
        $_SERVER['REQUEST_URI']    = '/donation/?campaign=' . $slug;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['campaign'] = $slug;
        global $_path_map_bg_to_en;
        ob_start();
        require $_SERVER['DOCUMENT_ROOT'] . '/donation/index.php';
        return (string) ob_get_clean();
    }

    #[RunInSeparateProcess]
    public function testFormShowsOpenCampaignAndHidesRecipientChoice(): void
    {
        $c = $this->campaign('active');
        try {
            $html = $this->renderForm($c['slug']);
            $this->assertStringContainsString('<input type="hidden" name="campaign" value="' . $c['slug'] . '">', $html);
            $this->assertStringContainsString('Даряваш за:', $html);
            $this->assertStringContainsString('<strong>За покрив</strong>', $html);
            $this->assertStringNotContainsString('name="donation_recipient"', $html);
        } finally {
            get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$c['id']]);
        }
    }

    #[RunInSeparateProcess]
    public function testFormShowsNoticeForEndedCampaign(): void
    {
        $c = $this->campaign('completed');
        try {
            $html = $this->renderForm($c['slug']);
            $this->assertStringContainsString('вече е приключила', $html);
            $this->assertStringNotContainsString('name="campaign"', $html);
        } finally {
            get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$c['id']]);
        }
    }
}
