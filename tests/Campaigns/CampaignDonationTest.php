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

    public function testSlugFromPost(): void
    {
        $this->assertSame('za-pokriv', donation_campaign_slug_from_post(['donation_recipient' => 'campaign:za-pokriv']));
        $this->assertSame('old-tab', donation_campaign_slug_from_post(['donation_recipient' => 'foundation', 'campaign' => 'old-tab']));
        $this->assertSame('', donation_campaign_slug_from_post(['donation_recipient' => 'foundation']));
        $this->assertSame('', donation_campaign_slug_from_post(['donation_recipient' => ['x'], 'campaign' => ['y']]));
    }

    // ── the POST: which campaigns, with how much ─────────────────────────────

    /** Run $fn with general donations allowed or not, restoring the setting. */
    private function general(bool $on, callable $fn): mixed
    {
        return with_setting('donations_allow_general', $on ? '1' : '0', $fn);
    }

    /** Run $fn as a site with the campaign module off. */
    private function campaignsOff(callable $fn): mixed
    {
        $was = getenv('NGO_TEST_MODULES_OFF');
        putenv('NGO_TEST_MODULES_OFF=campaign');
        try { return $fn(); } finally { putenv($was === false ? 'NGO_TEST_MODULES_OFF' : "NGO_TEST_MODULES_OFF=$was"); }
    }

    public function testCheckoutBuildsOneOrderFromTheLines(): void
    {
        $src = (string) file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/donation/checkout.php');
        $this->assertStringContainsString('donation_lines_from_post($_POST, $order_lang)', $src);
        $this->assertStringContainsString('$campaign_id = donation_lines_campaign_id($lines)', $src);
        $this->assertStringContainsString('$items_json = json_encode($lines', $src);
        $this->assertMatchesRegularExpression('/invoice_data,consents,campaign_id\)/', $src);
    }

    public function testOneCampaignIsOneLineAndTagsTheOrder(): void
    {
        $c = $this->campaign('active');
        $r = donation_lines_from_post(['campaign_pick' => [$c['slug']], 'campaign_amount' => [$c['slug'] => '25']], 'bg');
        $this->assertSame([], $r['errors']);
        $this->assertSame(25.0, $r['total']);
        $this->assertCount(1, $r['lines']);
        $line = $r['lines'][0];
        $this->assertSame(['type' => 'donation', 'amount_eur' => 25.0, 'recipient' => donation_recipient_default(), 'campaign_id' => (int) $c['id']],
            array_intersect_key($line, array_flip(['type', 'amount_eur', 'recipient', 'campaign_id'])));
        $this->assertSame('Дарение за „За покрив“', $line['name_bg']);
        $this->assertSame('Donation to “For a roof”', $line['name_en']);
        $this->assertSame((int) $c['id'], donation_lines_campaign_id($r['lines']));
    }

    public function testTwoCampaignsAreTwoLinesOfOneOrderWithNoSingleCampaign(): void
    {
        $a = $this->campaign('active');
        $b = $this->campaign('active');
        $r = donation_lines_from_post(['campaign_pick' => [$a['slug'], $b['slug']],
                                       'campaign_amount' => [$a['slug'] => '30', $b['slug'] => '12']], 'bg');
        $this->assertSame([], $r['errors']);
        $this->assertSame(42.0, $r['total']);
        $this->assertSame([(int) $a['id'], (int) $b['id']], array_column($r['lines'], 'campaign_id'));
        $this->assertSame([30.0, 12.0], array_column($r['lines'], 'amount_eur'));
        $this->assertNull(donation_lines_campaign_id($r['lines']), 'several campaigns: orders.campaign_id stays empty');
    }

    public function testAnAmountForAnUntickedCampaignIsIgnored(): void
    {
        $a = $this->campaign('active');
        $b = $this->campaign('active');
        $r = donation_lines_from_post(['campaign_pick' => [$a['slug']],
                                       'campaign_amount' => [$a['slug'] => '10', $b['slug'] => 'not a number']], 'bg');
        $this->assertSame([], $r['errors']);
        $this->assertSame([(int) $a['id']], array_column($r['lines'], 'campaign_id'));
        $this->assertSame(10.0, $r['total']);
    }

    public function testAClosedOrUnknownCampaignIsRejectedPlainly(): void
    {
        $done  = $this->campaign('completed');
        $draft = $this->campaign('draft');
        $r = donation_lines_from_post(['campaign_pick' => [$done['slug']], 'campaign_amount' => [$done['slug'] => '10']], 'bg');
        $this->assertSame(['Кампанията „За покрив“ вече не приема дарения. Махни отметката от нея.'], $r['errors']);
        $this->assertSame([], $r['lines']);

        $r = donation_lines_from_post(['campaign_pick' => ['no-such-campaign-xyz'], 'campaign_amount' => ['no-such-campaign-xyz' => '10']], 'en');
        $this->assertSame(['One of the campaigns you picked no longer takes donations. Please choose again from the list.'], $r['errors']);

        $r = donation_lines_from_post(['campaign_pick' => [$draft['slug']], 'campaign_amount' => [$draft['slug'] => '10']], 'bg');
        $this->assertStringNotContainsString('За покрив', $r['errors'][0], "a draft's title is not public");

        $r = donation_lines_from_post(['campaign_pick' => ['<script>']], 'bg');
        $this->assertNotSame([], $r['errors']);
    }

    public function testEachAmountAndTheTotalAreLimited(): void
    {
        $a = $this->campaign('active');
        $b = $this->campaign('active');
        foreach (['', '0', '0.5', 'abc', '-5', '1e3'] as $bad) {
            $r = donation_lines_from_post(['campaign_pick' => [$a['slug']], 'campaign_amount' => [$a['slug'] => $bad]], 'bg');
            $this->assertSame(['Напиши сума поне 1 € за „За покрив“.'], $r['errors'], var_export($bad, true));
        }
        $r = donation_lines_from_post(['campaign_pick' => [$a['slug']], 'campaign_amount' => [$a['slug'] => '50001']], 'bg');
        $this->assertStringContainsString('над 50 000 €', $r['errors'][0]);

        $r = donation_lines_from_post(['campaign_pick' => [$a['slug']], 'campaign_amount' => [$a['slug'] => '50000']], 'bg');
        $this->assertSame([], $r['errors'], '50 000 € is still fine');

        $r = donation_lines_from_post(['campaign_pick' => [$a['slug'], $b['slug']],
                                       'campaign_amount' => [$a['slug'] => '30000', $b['slug'] => '30000']], 'bg');
        $this->assertSame(['Общата сума е 60 000,00 €, а най-голямото онлайн дарение е 50 000 €. Намали някоя от сумите.'], $r['errors']);
        $this->assertSame([], $r['lines']);
    }

    public function testAtLeastOneChoice(): void
    {
        $this->campaign('active');
        $this->general(true, function () {
            $r = donation_lines_from_post(['campaign_pick' => [], 'campaign_amount' => []], 'bg');
            $this->assertSame(['Избери поне една кампания (или общата подкрепа) и напиши сума.'], $r['errors']);
        });
        $this->general(false, function () {
            $r = donation_lines_from_post(['campaign_pick' => []], 'en');
            $this->assertSame(['Please pick at least one campaign and enter an amount.'], $r['errors']);
        });
    }

    public function testGeneralDonationGoesToThePickedRecipient(): void
    {
        $c = $this->campaign('active');
        $this->general(true, function () use ($c) {
            $r = donation_lines_from_post(['campaign_pick' => [], 'general_pick' => '1', 'amount' => '15',
                                           'donation_recipient' => 'not-a-recipient'], 'bg');
            $this->assertSame([], $r['errors']);
            $this->assertSame([['type' => 'donation', 'amount_eur' => 15.0, 'recipient' => donation_recipient_default()]], $r['lines']);
            $this->assertNull(donation_lines_campaign_id($r['lines']));

            // A campaign and general support together: one order, two lines, no single campaign.
            $r = donation_lines_from_post(['campaign_pick' => [$c['slug']], 'campaign_amount' => [$c['slug'] => '5'],
                                           'general_pick' => '1', 'amount' => '7'], 'bg');
            $this->assertSame([], $r['errors']);
            $this->assertSame(12.0, $r['total']);
            $this->assertNull(donation_lines_campaign_id($r['lines']));

            $r = donation_lines_from_post(['campaign_pick' => [$c['slug']], 'campaign_amount' => [$c['slug'] => '5'],
                                           'general_pick' => '1', 'amount' => ''], 'bg');
            $this->assertSame(['Напиши сума поне 1 € за общата подкрепа.'], $r['errors']);
        });
    }

    public function testGeneralDonationTurnedOffWhileACampaignIsOpen(): void
    {
        $this->campaign('active');
        $this->general(false, function () {
            $r = donation_lines_from_post(['campaign_pick' => [], 'general_pick' => '1', 'amount' => '15'], 'bg');
            $this->assertSame(['В момента даряваме само за кампаниите — избери поне една от тях.'], $r['errors']);
            // …but with the campaign module off there is nothing else to give to: general it is.
            $this->campaignsOff(function () {
                $r = donation_lines_from_post(['general_pick' => '1', 'amount' => '15'], 'bg');
                $this->assertSame([], $r['errors']);
                $this->assertSame(15.0, $r['total']);
            });
        });
    }

    public function testEndedNoticeAsksForAnotherCampaignWhileGeneralIsOff(): void
    {
        $this->campaign('active');
        $ended = $this->campaign('completed');
        $this->general(false, function () use ($ended) {
            $this->assertStringContainsString('избери друга от списъка', donation_campaign_from_request(['campaign' => $ended['slug']], 'bg')['notice']);
            $this->assertStringContainsString('choose another one', donation_campaign_from_request(['campaign' => $ended['slug']], 'en')['notice']);
        });
        $this->general(true, function () use ($ended) {
            $this->assertStringContainsString('общата дейност', donation_campaign_from_request(['campaign' => $ended['slug']], 'bg')['notice']);
        });
    }

    public function testAFormStillOpenInATabFromBeforeStillWorks(): void
    {
        $c = $this->campaign('active');
        foreach ([['donation_recipient' => 'campaign:' . $c['slug'], 'amount' => '15'], ['campaign' => $c['slug'], 'amount' => '15']] as $post) {
            $r = donation_lines_from_post($post, 'bg');
            $this->assertSame([], $r['errors']);
            $this->assertSame([(int) $c['id']], array_column($r['lines'], 'campaign_id'));
            $this->assertSame(15.0, $r['total']);
        }
        $this->general(true, function () {
            $r = donation_lines_from_post(['amount' => '20', 'donation_recipient' => donation_recipient_default()], 'bg');
            $this->assertSame([], $r['errors'], 'a plain amount is the general donation');
            $this->assertArrayNotHasKey('campaign_id', $r['lines'][0]);
        });
    }

    public function testARejectedFormKeepsTicksAndAmounts(): void
    {
        start_session();
        donation_form_fail(['x'], ['campaign_pick' => ['za-pokriv', '<bad>', ['x']], 'campaign_amount' => ['za-pokriv' => ' 25 ', 'BAD KEY' => '1', 'x-y' => ['no']],
                                   'general_pick' => '1']);
        $old = donation_form_state()['old'];
        $this->assertSame(['za-pokriv'], $old['campaign_pick']);
        $this->assertSame(['za-pokriv' => '25'], $old['campaign_amount']);
        $this->assertSame('1', $old['general_pick']);
    }

    // ── the campaign's recipient ─────────────────────────────────────────────

    public function testACampaignsDonationsGoToItsRecipient(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ext') . '.php';
        file_put_contents($f, '<?php return ["recipients" => [
            "foundation" => ["label_bg" => "Фондацията", "purpose_bg" => "П", "default" => true],
            "centre"     => ["label_bg" => "Центърът", "purpose_bg" => "За центъра"],
        ]];');
        $GLOBALS['_om_site_extensions_file'] = $f;
        try {
            $mk = fn (string $rec) => campaign_by_id(self::$ids[] = campaign_save([
                'slug' => 'test-don-' . bin2hex(random_bytes(4)), 'title' => 'За покрив', 'goal_eur' => 100, 'status' => 'active', 'recipient' => $rec]));
            $centre = $mk('centre');
            $this->assertSame('centre', $centre['recipient']);
            $this->assertSame('centre', campaign_recipient($centre));
            $this->assertSame('foundation', $mk('<script>')['recipient'], 'only one of the site\'s recipients is kept');
            $this->assertNull($mk('')['recipient'], 'none given: the default, stored as empty');

            $r = donation_lines_from_post(['campaign_pick' => [$centre['slug']], 'campaign_amount' => [$centre['slug'] => '10']], 'bg');
            $this->assertSame('centre', $r['lines'][0]['recipient'], 'the line carries it, so certificates and reports count it for the centre');
        } finally {
            unset($GLOBALS['_om_site_extensions_file']);
            @unlink($f);
        }
    }

    public function testMigrationAddsTheRecipientColumn(): void
    {
        $sql = (string) file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/migrations/067_campaign_recipient.sql');
        $this->assertMatchesRegularExpression('/ALTER TABLE campaigns ADD COLUMN recipient VARCHAR\(40\) NULL;/', $sql);
        $this->assertCount(1, glob($_SERVER['DOCUMENT_ROOT'] . '/migrations/067_*.sql'));
    }

    // ── the form ─────────────────────────────────────────────────────────────

    private function renderForm(string $slug): string
    {
        $_SERVER['REQUEST_URI']    = '/donation/' . ($slug !== '' ? '?campaign=' . $slug : '');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['campaign'] = $slug;
        global $_path_map_bg_to_en;
        ob_start();
        require $_SERVER['DOCUMENT_ROOT'] . '/donation/index.php';
        return (string) ob_get_clean();
    }

    private function cleanup(array ...$cs): void
    {
        foreach ($cs as $c) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$c['id']]);
    }

    #[RunInSeparateProcess]
    public function testCampaignsComeFirstAndTheButtonTicksItsCampaign(): void
    {
        $c     = $this->campaign('active');
        $other = $this->campaign('active');
        try {
            $html = $this->general(true, fn () => $this->renderForm($c['slug']));
            $pick = strpos($html, 'name="campaign_pick[]"');
            $this->assertNotFalse($pick);
            $this->assertLessThan(strpos($html, 'id="donName"'), $pick, 'the campaigns come before the name and email');
            $this->assertMatchesRegularExpression('/value="' . $c['slug'] . '"\s+data-don-pick aria-controls="[^"]+"\s+checked/', $html);
            $this->assertDoesNotMatchRegularExpression('/value="' . $other['slug'] . '"\s+data-don-pick aria-controls="[^"]+"\s+checked/', $html);
            $this->assertMatchesRegularExpression('/name="campaign_amount\[' . $c['slug'] . '\]"[^>]*autofocus/', $html, 'its amount box gets the focus');
            $this->assertStringContainsString('name="campaign_amount[' . $other['slug'] . ']"', $html, 'every amount box is in the page, for a browser without JavaScript');
            $this->assertStringContainsString('href="' . campaign_path($c, 'bg') . '" target="_blank" rel="noopener"', $html);
            $this->assertStringContainsString('id="donTotal" role="status" aria-live="polite"', $html);
            $this->assertStringContainsString('Подкрепи нашите кампании', $html, 'the heading');
            $this->assertStringContainsString('name="general_pick"', $html, 'general support is offered');
            $this->assertStringNotContainsString('name="campaign"', $html);
        } finally {
            $this->cleanup($c, $other);
        }
    }

    #[RunInSeparateProcess]
    public function testGeneralSupportCanBeTurnedOff(): void
    {
        $c = $this->campaign('active');
        try {
            $html = $this->general(false, fn () => $this->renderForm(''));
            $this->assertStringContainsString('name="campaign_pick[]"', $html);
            $this->assertStringNotContainsString('name="general_pick"', $html);
            $this->assertStringNotContainsString('name="amount"', $html);
        } finally {
            $this->cleanup($c);
        }
    }

    #[RunInSeparateProcess]
    public function testWithoutAnOpenCampaignTheFormIsTheGeneralDonation(): void
    {
        $c = $this->campaign('active');
        try {
            $html = $this->general(false, fn () => $this->campaignsOff(fn () => $this->renderForm('')));
            $this->assertStringNotContainsString('name="campaign_pick[]"', $html);
            $this->assertMatchesRegularExpression('/name="amount"[^>]*required/', $html, 'never an empty form, even with general donations off');
            $this->assertStringContainsString('<input type="hidden" name="general_pick" value="1">', $html);
            $this->assertStringNotContainsString('Подкрепи нашите кампании', $html, 'the page keeps its own heading');
        } finally {
            $this->cleanup($c);
        }
    }

    #[RunInSeparateProcess]
    public function testFormListsOnlyOpenCampaigns(): void
    {
        $open  = $this->campaign('active');
        $ended = $this->campaign('active', '2020-01-01');
        $draft = $this->campaign('draft');
        try {
            $html = $this->renderForm('');
            $this->assertStringContainsString('value="' . $open['slug'] . '"', $html);
            $this->assertStringNotContainsString($ended['slug'], $html);
            $this->assertStringNotContainsString($draft['slug'], $html);
        } finally {
            $this->cleanup($open, $ended, $draft);
        }
    }

    #[RunInSeparateProcess]
    public function testARejectedFormShowsTheTicksAgain(): void
    {
        $a = $this->campaign('active');
        $b = $this->campaign('active');
        try {
            start_session();
            donation_form_fail(['Моля въведете вашите имена.'], ['campaign_pick' => [$b['slug']], 'campaign_amount' => [$a['slug'] => '3', $b['slug'] => '44']]);
            $html = $this->renderForm('');
            $this->assertMatchesRegularExpression('/value="' . $b['slug'] . '"\s+data-don-pick aria-controls="[^"]+"\s+checked/', $html);
            $this->assertDoesNotMatchRegularExpression('/value="' . $a['slug'] . '"\s+data-don-pick aria-controls="[^"]+"\s+checked/', $html);
            $this->assertMatchesRegularExpression('/name="campaign_amount\[' . $b['slug'] . '\]"[^>]*\s+value="44"/', $html);
            $this->assertStringContainsString('Моля въведете вашите имена.', $html);
        } finally {
            $this->cleanup($a, $b);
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
            $this->cleanup($c);
        }
    }
}
