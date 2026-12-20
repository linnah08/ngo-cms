<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A campaign's hand-typed expenses („Разходи, въведени ръчно“) each pick one of
 * the campaign's expense types — including a type added in the same save.
 */
#[Group('db')]
#[Group('campaigns')]
final class CampaignManualExpenseTypeTest extends TestCase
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
        foreach ($this->made as $id) get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$id]);
    }

    private function campaign(): array
    {
        $id = campaign_save(['slug' => 'test-mxt-' . bin2hex(random_bytes(4)), 'title' => 'Ръчни видове', 'goal_eur' => 100, 'status' => 'active']);
        $this->made[] = $id;
        return campaign_by_id($id);
    }

    private function post(array $c, array $extra): array
    {
        return run_admin_page('admin/campaigns.php', $extra + ['action' => 'save', 'id' => $c['id'], 'slug' => $c['slug'], 'title' => $c['title'],
                                                      'goal_eur' => '100', 'status' => 'active']);
    }

    /** @return list<array{label:string, label_en:string, type_id:?int}> */
    private function stored(int $cid): array
    {
        $st = get_pdo()->prepare('SELECT label, label_en, expense_type_id FROM campaign_expenses WHERE campaign_id = ? ORDER BY id');
        $st->execute([$cid]);
        return array_map(fn($r) => ['label' => $r['label'], 'label_en' => $r['label_en'],
                                    'type_id' => $r['expense_type_id'] === null ? null : (int) $r['expense_type_id']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private function typeIds(int $cid, bool $withRemoved = false): array
    {
        return array_column(campaign_expense_types(get_pdo(), $cid, $withRemoved), 'id', 'label');
    }

    public function test_a_type_added_in_the_same_save_can_be_picked(): void
    {
        $c = $this->campaign();
        $r = $this->post($c, [
            'type_id' => [''], 'type_key' => ['n1000'], 'type_label' => ['Транспорт'], 'type_label_en' => ['Transport'],
            'exp_date' => ['2026-12-01', '2026-12-02'], 'exp_type' => ['n1000', 'n1000'], 'exp_old' => ['', ''],
            'exp_label' => ['Такси до болницата', ''], 'exp_label_en' => ['Taxi to hospital', ''], 'exp_amount' => ['20', '5'],
        ]);
        $this->assertSame(302, $r['status'], $r['body']);
        $tid = $this->typeIds((int) $c['id'])['Транспорт'];
        $rows = $this->stored((int) $c['id']);
        $this->assertSame([$tid, $tid], array_column($rows, 'type_id'));
        $this->assertSame('', $rows[1]['label'], 'the note is optional once a type is picked');

        $pub = campaign_public_expenses((int) $c['id']);
        $this->assertSame(['Транспорт — Такси до болницата', 'Транспорт'], array_column($pub, 'label_bg'));
        $this->assertSame(['Transport — Taxi to hospital', 'Transport'], array_column($pub, 'label_en'));
    }

    public function test_an_existing_type_is_picked_by_its_key(): void
    {
        $c = $this->campaign();
        campaign_expense_types_save(get_pdo(), (int) $c['id'], [['label' => 'Храна', 'label_en' => '']]);
        $tid = $this->typeIds((int) $c['id'])['Храна'];
        $r = $this->post($c, [
            'type_id' => [(string) $tid], 'type_key' => ['t' . $tid], 'type_label' => ['Храна'], 'type_label_en' => [''],
            'exp_date' => ['2026-12-01'], 'exp_type' => ['t' . $tid], 'exp_old' => [''],
            'exp_label' => ['Обяд'], 'exp_label_en' => [''], 'exp_amount' => ['12'],
        ]);
        $this->assertSame(302, $r['status'], $r['body']);
        $this->assertSame($tid, $this->stored((int) $c['id'])[0]['type_id']);
        $this->assertSame('Храна — Обяд', campaign_public_expenses((int) $c['id'])[0]['label_en'], 'no EN at all: the BG words');
    }

    public function test_a_new_row_without_a_type_stops_the_save(): void
    {
        $c = $this->campaign();
        $r = $this->post($c, [
            'type_id' => [''], 'type_key' => ['n1000'], 'type_label' => ['Транспорт'], 'type_label_en' => [''],
            'exp_date' => ['2026-12-01'], 'exp_type' => [''], 'exp_old' => [''],
            'exp_label' => ['Нещо'], 'exp_label_en' => [''], 'exp_amount' => ['10'],
            'title' => 'Ново заглавие',
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Разход, ред 1: изберете вид', $r['body']);
        $this->assertSame('Ръчни видове', campaign_by_id((int) $c['id'])['title'], 'nothing is half-saved');
        $this->assertSame([], $this->typeIds((int) $c['id']));
        $this->assertStringContainsString('value="Нещо"', $r['body'], 'what was typed stays on the form');
    }

    public function test_a_campaign_without_types_says_to_add_them_first(): void
    {
        $c = $this->campaign();
        $r = $this->post($c, [
            'exp_date' => ['2026-12-01'], 'exp_type' => [''], 'exp_old' => [''],
            'exp_label' => ['Нещо'], 'exp_label_en' => [''], 'exp_amount' => ['10'],
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Видове разходи', $r['body']);
        $this->assertStringContainsString('първо добавете', $r['body']);
    }

    public function test_an_old_row_without_a_type_still_saves(): void
    {
        $c = $this->campaign();
        campaign_expenses_replace((int) $c['id'], [['date' => '2026-01-05', 'label' => 'Стар разход', 'label_en' => '', 'amount' => '12']]);
        $body = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => (string) $c['id']]])['body'];
        $this->assertMatchesRegularExpression('/name="exp_old\[\]" value="1"/', $body);
        $this->assertStringContainsString('— изберете вид —', $body);

        $r = $this->post($c, [
            'exp_date' => ['2026-01-05'], 'exp_type' => [''], 'exp_old' => ['1'],
            'exp_label' => ['Стар разход'], 'exp_label_en' => [''], 'exp_amount' => ['12'], 'title' => 'Сменено',
        ]);
        $this->assertSame(302, $r['status'], $r['body']);
        $this->assertSame('Стар разход', campaign_public_expenses((int) $c['id'])[0]['label_bg']);
    }

    public function test_an_old_row_still_needs_a_note_without_a_type(): void
    {
        $c = $this->campaign();
        $r = $this->post($c, [
            'exp_date' => ['2026-01-05'], 'exp_type' => [''], 'exp_old' => ['1'],
            'exp_label' => [''], 'exp_label_en' => [''], 'exp_amount' => ['12'],
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('напиши за какво е разходът', $r['body']);
    }

    public function test_a_type_from_another_campaign_is_refused(): void
    {
        $c = $this->campaign();
        $other = $this->campaign();
        campaign_expense_types_save(get_pdo(), (int) $other['id'], [['label' => 'Чужд', 'label_en' => '']]);
        $foreign = $this->typeIds((int) $other['id'])['Чужд'];
        $r = $this->post($c, [
            'exp_date' => ['2026-12-01'], 'exp_type' => ['t' . $foreign], 'exp_old' => [''],
            'exp_label' => ['Нещо'], 'exp_label_en' => [''], 'exp_amount' => ['10'],
        ]);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('изберете вид', $r['body']);
        $this->assertSame([], $this->stored((int) $c['id']));
    }

    public function test_removing_a_type_a_manual_expense_uses_keeps_its_name(): void
    {
        $c = $this->campaign();
        campaign_expense_types_save(get_pdo(), (int) $c['id'], [['label' => 'Глоба', 'label_en' => 'Fine'], ['label' => 'Храна', 'label_en' => '']]);
        $ids = $this->typeIds((int) $c['id']);
        $this->post($c, [
            'type_id' => [(string) $ids['Глоба'], (string) $ids['Храна']], 'type_key' => ['t' . $ids['Глоба'], 't' . $ids['Храна']],
            'type_label' => ['Глоба', 'Храна'], 'type_label_en' => ['Fine', ''],
            'exp_date' => ['2026-12-01'], 'exp_type' => ['t' . $ids['Глоба']], 'exp_old' => [''],
            'exp_label' => [''], 'exp_label_en' => [''], 'exp_amount' => ['50'],
        ]);
        // Now „Глоба“ is taken off the list, while the expense keeps it.
        $r = $this->post($c, [
            'type_id' => [(string) $ids['Храна']], 'type_key' => ['t' . $ids['Храна']], 'type_label' => ['Храна'], 'type_label_en' => [''],
            'exp_date' => ['2026-12-01'], 'exp_type' => ['t' . $ids['Глоба']], 'exp_old' => [''],
            'exp_label' => [''], 'exp_label_en' => [''], 'exp_amount' => ['50'],
        ]);
        $this->assertSame(302, $r['status'], $r['body']);
        $this->assertArrayNotHasKey('Глоба', $this->typeIds((int) $c['id']));
        $this->assertArrayHasKey('Глоба', $this->typeIds((int) $c['id'], true), 'hidden, not deleted');
        $this->assertSame('Глоба', campaign_public_expenses((int) $c['id'])[0]['label_bg']);

        $body = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => (string) $c['id']]])['body'];
        $this->assertStringContainsString('Глоба (махнат)', $body);
    }

    public function test_a_type_removed_in_the_same_save_as_it_is_picked_is_kept(): void
    {
        $c = $this->campaign();
        campaign_expense_types_save(get_pdo(), (int) $c['id'], [['label' => 'Глоба', 'label_en' => '']]);
        $gid = $this->typeIds((int) $c['id'])['Глоба'];
        // Without scripts the list doesn't follow: the row still names a type left off the list.
        $r = $this->post($c, [
            'exp_date' => ['2026-12-01'], 'exp_type' => ['t' . $gid], 'exp_old' => [''],
            'exp_label' => [''], 'exp_label_en' => [''], 'exp_amount' => ['50'],
        ]);
        $this->assertSame(302, $r['status'], $r['body']);
        $this->assertSame($gid, $this->stored((int) $c['id'])[0]['type_id']);
        $this->assertArrayHasKey('Глоба', $this->typeIds((int) $c['id'], true));
    }

    public function test_edit_form_has_a_labelled_type_list_per_row(): void
    {
        $c = $this->campaign();
        campaign_expense_types_save(get_pdo(), (int) $c['id'], [['label' => 'Транспорт', 'label_en' => '']]);
        $tid = $this->typeIds((int) $c['id'])['Транспорт'];
        get_pdo()->prepare('INSERT INTO campaign_expenses (campaign_id, expense_date, label, label_en, amount, expense_type_id) VALUES (?,?,?,?,?,?)')
            ->execute([$c['id'], '2026-12-01', '', '', 10, $tid]);
        $body = run_admin_page('admin/campaigns.php', [], ['method' => 'GET', 'get' => ['edit' => (string) $c['id']]])['body'];
        $this->assertMatchesRegularExpression('/<label[^>]+for="exp0t"[^>]*>Вид<\/label>/u', $body);
        $this->assertMatchesRegularExpression('/<select id="exp0t" name="exp_type\[\]"/', $body);
        $this->assertStringContainsString('<option value="t' . $tid . '" selected>Транспорт</option>', $body);
        $this->assertStringContainsString('name="type_key[]" value="t' . $tid . '"', $body);
        $this->assertMatchesRegularExpression('/name="exp_old\[\]" value=""/', $body);
    }
}
