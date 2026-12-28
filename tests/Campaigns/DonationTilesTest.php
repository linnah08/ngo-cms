<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * /donation/ starts with the open campaigns as tiles (templates/donation-tiles.php),
 * ticked one or more, an amount each; their inputs post with the form below
 * (form="donationForm").
 */
#[Group('db')]
#[Group('campaigns')]
final class DonationTilesTest extends TestCase
{
    private array $made = [];

    protected function setUp(): void
    {
        if (!test_db_available()) $this->markTestSkipped('No DB configured.');
        skip_unless_modules_on('campaign', 'donations');
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/donation.php';
    }

    protected function tearDown(): void
    {
        if (!test_db_available()) return;
        foreach ($this->made as $id) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(string $title, string $status = 'active'): array
    {
        $id = campaign_save(['slug' => 'test-tile-' . bin2hex(random_bytes(4)), 'title' => $title, 'title_en' => "$title EN",
                             'goal_eur' => 200, 'status' => $status, 'end_date' => null,
                             'image' => '/uploads/test-tile.jpg', 'text' => '<p>Текст за ' . $title . ' и още думи.</p>']);
        $this->made[] = $id;
        return campaign_by_id($id);
    }

    private function render(string $lang = 'bg', array $get = []): string
    {
        $_GET = $get;
        ob_start();
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/donation-form.php';
        return (string) ob_get_clean();
    }

    #[RunInSeparateProcess]
    public function testTilesComeBeforeTheFormAndPostWithIt(): void
    {
        $a = $this->campaign('Покрив');
        $html = with_setting('donations_allow_general', '1', fn () => $this->render());

        $tiles = strpos($html, 'id="donChoices"');
        $this->assertNotFalse($tiles);
        $this->assertLessThan(strpos($html, '<form method="POST" action="/donation/checkout.php"'), $tiles, 'the tiles come first');
        $this->assertStringContainsString('name="campaign_pick[]" value="' . $a['slug'] . '"', $html);
        $this->assertStringContainsString('name="campaign_amount[' . $a['slug'] . ']"', $html);
        $this->assertStringContainsString('src="/uploads/test-tile.jpg"', $html, 'the campaign photo');
        $this->assertStringContainsString('Текст за Покрив', $html, 'a short summary');
        $this->assertStringContainsString('от 200', $html, 'its progress');
        $this->assertStringContainsString('href="/kampanii/' . $a['slug'] . '/"', $html);
        $this->assertStringContainsString('name="general_pick" value="1"', $html, 'the general support tile, while it is on');
        $this->assertStringContainsString('data-don-summary', $html, 'the form lists what was picked');
        preg_match_all('/<(?:input|select|textarea)\b[^>]*>/', substr($html, $tiles, strpos($html, '<section id="donation"') - $tiles), $all);
        foreach ($all[0] as $input) $this->assertStringContainsString('form="donationForm"', $input, 'every tile field posts with the form');
        preg_match_all('/<input\b[^>]*data-don-pick[^>]*>/', $html, $m);
        $this->assertNotEmpty($m[0]);
        foreach ($m[0] as $input) $this->assertStringNotContainsString('checked', $input, 'nothing is ticked on arrival');
    }

    #[RunInSeparateProcess]
    public function testNoGeneralTileWhileGeneralDonationsAreOff(): void
    {
        $this->campaign('Покрив');
        $html = with_setting('donations_allow_general', '0', fn () => $this->render());
        $this->assertStringNotContainsString('name="general_pick"', $html);
    }

    #[RunInSeparateProcess]
    public function testACampaignsDonateButtonArrivesWithItTicked(): void
    {
        $a = $this->campaign('Покрив');
        $html = $this->render('bg', ['campaign' => $a['slug']]);
        $this->assertMatchesRegularExpression('/value="' . preg_quote($a['slug'], '/') . '"\s+data-don-pick[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/name="campaign_amount\[' . preg_quote($a['slug'], '/') . '\]"[^>]*autofocus/', $html);
    }

    #[RunInSeparateProcess]
    public function testEnglishTiles(): void
    {
        $a = $this->campaign('Покрив');
        $html = $this->render('en');
        $this->assertStringContainsString('Покрив EN', $html);
        $this->assertStringContainsString('Give to this campaign', $html);
        $this->assertStringContainsString('href="/en/campaigns/' . $a['slug'] . '/"', $html);
    }

    /** Under every amount: a „Дари сега“ button that leads down to the donor's details. */
    #[RunInSeparateProcess]
    public function testEveryTileHasAButtonDownToTheForm(): void
    {
        $this->campaign('Покрив');
        $html = with_setting('donations_allow_general', '1', fn () => $this->render());

        preg_match_all('/<button\b[^>]*data-don-next[^>]*>.*?<\/button>/s', $html, $m);
        $this->assertCount(substr_count($html, '<div data-don-tile'), $m[0], 'one per tile, general support too');
        foreach ($m[0] as $button) {
            $this->assertStringContainsString('type="button"', $button, 'it leads to the form, it does not send it');
            $this->assertStringContainsString('Дари сега', $button);
        }
        $this->assertStringContainsString('id="donSummary" tabindex="-1"', $html, 'where the button leads');
        $this->assertStringContainsString('Напиши сума поне 1 € за „Покрив“.', $html, 'what it says without an amount');
    }

    #[RunInSeparateProcess]
    public function testTheTileButtonInEnglish(): void
    {
        $this->campaign('Покрив');
        $html = $this->render('en');
        $this->assertMatchesRegularExpression('/<button\b[^>]*data-don-next[^>]*>(?:\s*<span[^>]*>)*\s*Donate now/', $html);
        $this->assertStringContainsString('Please enter at least 1 € for “Покрив EN”.', $html);
    }

    #[RunInSeparateProcess]
    public function testWithoutAnOpenCampaignTheFormIsOneGeneralDonation(): void
    {
        if (donation_open_campaigns()) $this->markTestSkipped('This database has open campaigns.');
        $html = $this->render();
        $this->assertStringNotContainsString('data-don-tile', $html);
        $this->assertStringContainsString('<input type="hidden" name="general_pick" value="1">', $html);
    }
}
