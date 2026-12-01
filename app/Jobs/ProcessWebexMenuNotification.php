<?php

namespace App\Jobs;

use App\Libraries\WebexApi;
use App\Models\DishCategory;
use App\Models\Tenant;
use App\Traits\JobLogging;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Sleep;

class ProcessWebexMenuNotification implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, JobLogging, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 300;

    /**
     * A menu message younger than this gets edited silently: the update reply would land right under it.
     */
    public const UPDATE_REPLY_MIN_AGE_MINUTES = 2;

    /**
     * Create a new job instance.
     */
    public function __construct(public Tenant $tenant, public array $room, public array $menu, public ?string $date, public ?bool $notifyUpdate = false, public ?string $initiator = null)
    {
        $this->tenant = $tenant;
        $this->room = $room;
        $this->menu = $menu;
        $this->date = $date;
        $this->notifyUpdate = $notifyUpdate;
        $this->initiator = $initiator;
    }

    /**
     * Execute the job.
     */
    public function handleLoggedJob(): void
    {
        if (! $this->tenant || ! $this->tenant->webex_bearer_token) {
            $this->logJob('Webex configuration not found for tenant, aborting');

            return;
        }

        if ($this->room['isReadOnly']) {
            $this->logJob('Skipping read-only Webex room "'.$this->room['title'].'" '.$this->room['id']);

            return;
        }
        if (! $this->menu) {
            $this->logJob('No menu for date '.$this->date.', skipping');

            return;
        }
        $api = app(WebexApi::class, ['tenant' => $this->tenant]);
        $date = Carbon::parse($this->date);
        $categories = DishCategory::where('tenant_id', $this->tenant->id)
            ->whereNull('parent_id')
            ->with(['children' => function ($query) {
                $query->orderBy('sort_order');
            }])
            ->orderBy('sort_order')
            ->get()
            ->groupBy('type');
        $html = view('webex.menu', ['tenant' => $this->tenant, 'menu' => $this->menu, 'date' => $date, 'categories' => $categories])->render();
        $this->logJob('Working on Webex room "'.$this->room['title'].'" '.$this->room['id']);
        $messages = $api->getMessages($this->room['id']);
        Sleep::for(1)->second();
        $this->logJob('Messages retrieved', 'info', ['messages' => $messages]);
        foreach ($messages['items'] as $message) {
            if ($message['personEmail'] !== $this->tenant->webex_bot_name) {
                continue;
            }
            if (str_contains($message['text'], route('menus', ['tenantSlug' => $this->tenant->slug, 'date' => $this->date]))) {
                $this->logJob('Updating message in Webex room "'.$this->room['title'].'" '.$this->room['id']);
                $this->logJob('HTML content', 'info', ['html' => $html]);
                try {
                    $api->updateMessage($message['id'], $this->room['id'], $html);
                } catch (\Exception $e) {
                    if (str_contains($e->getMessage(), 'Max allowed number of edits per activity reached')) {
                        $this->logJob($e->getMessage(), 'error');
                        $this->logJob('Max allowed number of edits per activity reached. Posting a new message instead.');
                        Sleep::for(2)->seconds();
                        $api->postMessage($this->room['id'], $html);

                        return;
                    } else {
                        throw $e;
                    }
                }
                Sleep::for(2)->seconds();
                if (! $this->notifyUpdate) {
                    return;
                }
                if (Carbon::parse($message['created'])->gt(now()->subMinutes(self::UPDATE_REPLY_MIN_AGE_MINUTES))) {
                    $this->logJob('Message posted less than '.self::UPDATE_REPLY_MIN_AGE_MINUTES.' minutes ago, skipping the update reply');

                    return;
                }
                $html = 'Menu mis à jour à '.date('H\hi');
                if ($this->initiator) {
                    $html .= ' <small>par '.$this->initiator.'</small>';
                }
                $html .= '<@personEmail:'.$this->tenant->webex_bot_name.'| >';
                $this->logJob('Posting reply message in Webex room "'.$this->room['title'].'" '.$this->room['id']);
                $this->logJob('Reply HTML content', 'info', ['html' => $html]);
                $api->postMessage($this->room['id'], $html, $message['id']);
                Sleep::for(2)->seconds();

                return;
            }
        }

        $this->logJob('Posting message to Webex room "'.$this->room['title'].'" '.$this->room['id']);
        $this->logJob('HTML content', 'info', ['html' => $html]);
        $api->postMessage($this->room['id'], $html);
        Sleep::for(2)->seconds();
    }

    public function uniqueId(): string
    {
        return $this->tenant->id.' - '.$this->room['id'];
    }
}
