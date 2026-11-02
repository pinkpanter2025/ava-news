<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\NewsStatus;
use App\Filament\Resources\Polls\Pages\CreatePoll;
use App\Filament\Resources\Polls\Pages\EditPoll;
use App\Filament\Resources\Polls\Pages\ListPolls;
use App\Filament\Resources\Polls\PollResource;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Services\AdminActionException;
use App\Services\Polls\PollResults;
use App\Services\Polls\PollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** نظرسنجی: ساخت با گزینه‌ها، ترتیب، تاریخ، اتصال به خبر، نتایج با درصد و قفل حذف گزینه/نظرسنجی دارای رأی */
class PollManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private int $voteSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    /**
     * @param  list<string>  $titles
     */
    private function makePoll(array $titles = ['الف', 'ب', 'ج']): Poll
    {
        $poll = Poll::create(['question' => ['fa' => 'سؤال آزمایشی؟', 'en' => 'Test?'], 'is_active' => true]);

        foreach ($titles as $index => $title) {
            $poll->options()->create(['title' => ['fa' => $title], 'sort_order' => $index + 1]);
        }

        return $poll->fresh() ?? $poll;
    }

    private function vote(PollOption $option): PollVote
    {
        $this->voteSequence++;

        return PollVote::create([
            'poll_id' => $option->poll_id,
            'poll_option_id' => $option->id,
            'ip' => '10.0.0.'.$this->voteSequence,
        ]);
    }

    public function test_only_editors_and_above_can_open_the_page(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(PollResource::canAccess());
        $this->get(PollResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(PollResource::canAccess(), $role);
            $this->get(PollResource::getUrl())->assertOk();
        }
    }

    public function test_create_saves_question_options_in_order_dates_and_news_link(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft);

        Livewire::test(CreatePoll::class)
            ->fillForm([
                'question' => ['fa' => 'بهترین فصل؟', 'en' => 'Best season?'],
                'is_active' => true,
                'starts_at' => '2030-01-01 10:00:00',
                'ends_at' => '2030-02-01 10:00:00',
                'news_id' => $news->id,
                'options' => [
                    ['title' => ['fa' => 'بهار', 'en' => '']],
                    ['title' => ['fa' => 'تابستان']],
                    ['title' => ['fa' => 'پاییز']],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $poll = Poll::query()->sole();
        $this->assertSame('بهترین فصل؟', $poll->getTranslation('question', 'fa'));
        $this->assertSame($news->id, $poll->news_id);
        $this->assertTrue($poll->news?->is($news));
        $this->assertSame('2030-02-01', $poll->ends_at?->format('Y-m-d'));
        $this->assertSame(['بهار', 'تابستان', 'پاییز'], $poll->options->map(fn (PollOption $o) => $o->getTranslation('title', 'fa'))->all());
        $this->assertSame([1, 2, 3], $poll->options->pluck('sort_order')->all());
        // زبان خالی در JSON ذخیره نمی‌شود
        $this->assertSame(['fa' => 'بهار'], $poll->options->first()?->getTranslations('title'));
    }

    public function test_end_date_must_be_after_start_date(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreatePoll::class)
            ->fillForm([
                'question' => ['fa' => 'سؤال؟'],
                'starts_at' => '2030-02-01 10:00:00',
                'ends_at' => '2030-01-01 10:00:00',
                'options' => [['title' => ['fa' => 'الف']], ['title' => ['fa' => 'ب']]],
            ])
            ->call('create')
            ->assertHasFormErrors(['ends_at']);

        $this->assertSame(0, Poll::query()->count());

        // سرور هم مستقل از فرم رد می‌کند
        $this->expectException(AdminActionException::class);
        app(PollService::class)->save(new Poll, [
            'question' => ['fa' => 'سؤال؟'],
            'starts_at' => '2030-02-01 10:00:00',
            'ends_at' => '2030-02-01 10:00:00',
        ]);
    }

    public function test_at_least_two_options_are_required(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreatePoll::class)
            ->fillForm(['question' => ['fa' => 'سؤال؟'], 'options' => [['title' => ['fa' => 'تنها']]]])
            ->call('create')
            ->assertHasFormErrors(['options']);
    }

    public function test_reordering_options_in_the_form_saves_the_new_order(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $poll = $this->makePoll();

        $component = Livewire::test(EditPoll::class, ['record' => $poll->getKey()]);
        $options = $component->get('data.options');
        $component->set('data.options', array_reverse($options, true))->call('save')->assertHasNoFormErrors();

        $this->assertSame(['ج', 'ب', 'الف'], $poll->options()->get()->map(fn (PollOption $o) => $o->getTranslation('title', 'fa'))->all());
    }

    public function test_option_with_votes_cannot_be_removed_but_unvoted_one_can(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $poll = $this->makePoll();
        [$voted, $free, $other] = $poll->options->all();
        $this->vote($voted);

        $component = Livewire::test(EditPoll::class, ['record' => $poll->getKey()]);
        $state = $component->get('data.options');

        // درخواست دستکاری‌شده: گزینه‌ی رأی‌دار از فرم برداشته شده است
        $withoutVoted = $state;
        unset($withoutVoted['record-'.$voted->id]);
        $component->set('data.options', $withoutVoted)->call('save')->assertNotified();

        $this->assertNotNull(PollOption::query()->find($voted->id));
        $this->assertSame(1, PollVote::query()->count());

        // گزینه‌ی بدون رأی قابل حذف است
        $withoutFree = $state;
        unset($withoutFree['record-'.$free->id]);
        Livewire::test(EditPoll::class, ['record' => $poll->getKey()])
            ->set('data.options', $withoutFree)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(PollOption::query()->find($free->id));
        $this->assertNotNull(PollOption::query()->find($other->id));
    }

    public function test_model_layer_blocks_deleting_voted_option_and_poll(): void
    {
        $poll = $this->makePoll();
        $voted = $poll->options->first();
        $this->assertNotNull($voted);
        $this->vote($voted);

        $this->assertFalse($voted->delete());
        $this->assertNotNull($voted->deletionBlockReason());
        $this->assertFalse($poll->delete());
        $this->assertSame(1, PollVote::query()->count());
        $this->assertSame(3, $poll->options()->count());

        // شمارنده‌ی کش هم به‌تنهایی قفل می‌کند
        $counted = $poll->options->last();
        $this->assertNotNull($counted);
        $counted->update(['votes_count' => 4]);
        $this->assertFalse($counted->fresh()?->delete());

        $this->expectException(AdminActionException::class);
        app(PollService::class)->deleteOption($voted);
    }

    public function test_table_delete_blocks_polls_with_votes_single_and_bulk(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $withVotes = $this->makePoll();
        $this->vote($withVotes->options->first() ?? throw new \LogicException('گزینه ندارد'));
        $free = $this->makePoll(['الف', 'ب']);

        Livewire::test(ListPolls::class)->callTableAction('delete', $withVotes);
        $this->assertNotNull(Poll::query()->find($withVotes->id));

        Livewire::test(ListPolls::class)->callTableBulkAction('delete', [$withVotes, $free])->assertNotified();
        $this->assertNotNull(Poll::query()->find($withVotes->id));
        $this->assertNull(Poll::query()->find($free->id));
        $this->assertSame(1, PollVote::query()->count());
    }

    public function test_results_show_percentages_from_recorded_votes_without_n_plus_one(): void
    {
        $poll = $this->makePoll();
        [$a, $b] = $poll->options->all();
        foreach (range(1, 3) as $ignored) {
            $this->vote($a);
        }
        $this->vote($b);
        // شمارنده‌ی کش عمداً غلط است: منبع حقیقت رأی‌های ثبت‌شده‌اند
        $a->update(['votes_count' => 99]);

        DB::enableQueryLog();
        $results = PollResults::for($poll);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $queries);
        $this->assertSame(4, $results['total']);
        $this->assertSame([3, 1, 0], array_column($results['options'], 'votes'));
        $this->assertSame([75.0, 25.0, 0.0], array_column($results['options'], 'percent'));

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(EditPoll::class, ['record' => $poll->getKey()])
            ->assertSeeHtml('width: 75%')
            ->assertSee('۷۵');
    }

    public function test_list_shows_state_and_counts(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $poll = $this->makePoll();
        $this->vote($poll->options->first() ?? throw new \LogicException('گزینه ندارد'));
        $inactive = $this->makePoll(['الف', 'ب']);
        $inactive->update(['is_active' => false]);

        Livewire::test(ListPolls::class)
            ->assertCanSeeTableRecords([$poll, $inactive])
            ->assertTableColumnStateSet('votes_count', '۱', $poll)
            ->assertTableColumnStateSet('options_count', '۳', $poll)
            ->assertTableColumnStateSet('state', 'فعال', $poll)
            ->assertTableColumnStateSet('state', 'غیرفعال', $inactive)
            ->filterTable('is_active', false)
            ->assertCanSeeTableRecords([$inactive])
            ->assertCanNotSeeTableRecords([$poll]);
    }
}
