<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\Event;
use App\Model\Entity\EventAsset;
use App\Model\Entity\EventImport;
use App\Model\Entity\EventReward;
use App\Model\Entity\GameTournament;
use App\Model\Entity\LiveTournament;
use App\Model\Table\EventAssetsTable;
use App\Service\EventImportService;
use App\Service\EventPrizeService;
use App\Service\EventScoringService;
use App\Service\LiveTournamentService;
use DomainException;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\Utility\Hash;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Events Controller
 *
 * The player-facing half (the current event, the history, the banner images) is
 * public, because the score page it hangs off is public. Everything that creates
 * or changes an event is behind requireAdmin().
 *
 * @property \App\Model\Table\EventsTable $Events
 */
class EventsController extends AppController
{
    /**
     * Images an administrator may upload as a banner, and the extension each
     * one is served with.
     *
     * @var array<int, string>
     */
    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_GIF => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
    ];

    /**
     * Upload ceiling. A banner is a strip a few hundred pixels wide; anything
     * near this is already a mistake.
     */
    private const MAX_IMAGE_BYTES = 3145728;

    /**
     * @inheritDoc
     */
    public function initialize(): void
    {
        parent::initialize();

        // The score page is public and the banner lives on it, so the pages the
        // banner leads to have to be readable without an account.
        $this->Authentication->allowUnauthenticated([
            'index', 'view', 'history', 'tournaments', 'banner', 'asset',
        ]);
    }

    /**
     * The current event: its dashboard, or an explanation that there is none.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function index()
    {
        return $this->redirect(['action' => 'tournaments']);
    }

    /**
     * One event's dashboard: the standings plus everything a player needs to
     * know about the rules, the prize and who to talk to.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function view(?string $id = null)
    {
        $event = $this->Events->find('withoutBanner')
            ->where(['Events.id' => $id])
            ->contain(['EventChests' => ['StandardChests'], 'EventRewards', 'GameTournaments' => ['fields' => ['id', 'game_type', 'name', 'display_name', 'duration_days', 'image_mime', 'modified']]])
            ->firstOrFail();

        if ($event->is_imported) {
            return $this->viewImported($event);
        }

        $results = (new EventScoringService())->resultsFor($event);

        $runningEvent = $this->Events->currentEvent();

        // Fines move the clan bank (Silver) or the next chest goal, so bankers run them too.
        $canManageBank = $this->canManageBank();
        if ($canManageBank && $event->status !== Event::STATUS_CANCELLED) {
            $fineService = new \App\Service\TournamentFineService();
            $this->set('fines', $fineService->finesOf($event));
            $this->set('fineRule', $fineService->ruleFor($event));
            $this->set('finePlayers', $fineService->finablePlayers($event));
            $chestFines = new \App\Service\ChestFineService();
            $this->set('fineTargets', $chestFines->targetOptions());
            $this->set('fineCycle', $chestFines->nextCycleStart()?->format('d/m/Y'));
        }
        $this->set('canManageBank', $canManageBank);

        $this->set('cakelte_theme', [
            'sidebar' => ['enable' => false],
            'navbar' => ['enable' => true],
        ]);

        $this->set(compact('event', 'results', 'runningEvent'));
    }

    /**
     * Everything that has already happened, plus what is coming next.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function history()
    {
        $this->paginate = [
            'limit' => 20,
        ];

        // ?tournament=<game type>[&variant=<variant>]: the events of one tournament of
        // the game. One type can hold several tournaments (1015 is Gold Rush, Silver
        // Rush...), told apart by the variant.
        $gameType = (int)$this->request->getQuery('tournament');
        $variant = (int)$this->request->getQuery('variant');
        $query = $this->Events->find('past');
        $tournamentName = null;
        if ($gameType > 0) {
            $live = $this->fetchTable('LiveTournaments')->find()
                ->where($variant > 0 ? ['game_key' => $gameType . ':' . $variant] : ['game_type' => $gameType])
                ->first();
            if ($variant > 0) {
                $query->where(['OR' => [
                    ['Events.game_tournament_key' => (string)$gameType],
                    ['Events.game_tournament_key' => $gameType . ':' . $variant],
                ]]);
                $entry = (new LiveTournamentService())->entriesOf($gameType, (string)$live?->name, $variant)[0] ?? null;
            } else {
                $query->where(['OR' => [
                    ['Events.game_tournament_key' => (string)$gameType],
                    ['Events.game_tournament_key LIKE' => $gameType . ':%'],
                ]]);
                $entry = $this->fetchTable('GameTournaments')->find('withoutImage')->where(['GameTournaments.game_type' => $gameType])->first();
            }
            $tournamentName = $entry?->displayName() ?? $live?->name ?? __('Game tournament {0}', $gameType);
        }
        $this->set(compact('gameType', 'tournamentName'));

        $events = $this->paginate($query);
        $upcoming = $this->Events->find('upcoming')->all()->toList();
        $running = $this->Events->find('running')->all()->toList();

        $this->set(compact('events', 'upcoming', 'running'));
    }

    /**
     * The game's tournaments and the goal each one starts with.
     *
     * The goal shown is the catalogue's default, the one the next tournament
     * of that type is created with; a past event keeps its own on its page.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function tournaments()
    {
        $tournaments = $this->fetchTable('GameTournaments')->find('withoutImage')
            ->where(['GameTournaments.name IS NOT' => null, 'GameTournaments.name !=' => ''])
            ->orderBy(['GameTournaments.name' => 'ASC', 'GameTournaments.game_type' => 'ASC'])
            ->all()
            ->toList();

        // The newest published result of each tournament, to link to.
        $lastResults = [];
        $published = $this->Events->find('withoutBanner')
            ->where(['Events.game_tournament_id IS NOT' => null, 'Events.published_at IS NOT' => null])
            ->orderBy(['Events.ends_at' => 'DESC'])
            ->all();
        foreach ($published as $event) {
            $lastResults[(int)$event->game_tournament_id] ??= $event;
        }

        $isAdmin = $this->isAdmin();

        // The game's Tournaments window, as the collector last read it.
        $liveService = new LiveTournamentService();
        $live = $liveService->current();
        $site = [];
        $itemIds = [];
        foreach (array_merge($live['active'], $live['upcoming']) as $entry) {
            $site[$entry->game_key] ??= $liveService->siteInfo((int)$entry->game_type, (string)$entry->name, (int)$entry->variant);
            // A tournament the catalogue lacks gets its own entry, even when its type
            // already has another one (1007:14 Arachne's Swarm beside 1007:1 Doomsday).
            if ($site[$entry->game_key]['tournament'] === null) {
                /** @var \App\Model\Table\GameTournamentsTable $gtTable */
                $gtTable = $this->fetchTable('GameTournaments');
                $gt = $gtTable->touchType((int)$entry->game_type, (string)$entry->variant, null, GameTournament::RANKING_DEFAULT, (string)$entry->name);
                if ($entry->name !== '') {
                    $gtTable->offerName($gt, $entry->name, GameTournament::SOURCE_JOURNAL);
                }
                if ($entry->icon || $entry->banner) {
                    $gtTable->updateAll(
                        array_filter(['game_icon' => $entry->icon, 'game_banner' => $entry->banner]),
                        ['id' => $gt->id]
                    );
                }
                $site[$entry->game_key]['tournament'] = $gt;
            }
            foreach ($site[$entry->game_key]['tournament']?->prizeSelection() ?? [] as $prize) {
                $itemIds[] = $prize['item_id'];
            }
            foreach ((array)$site[$entry->game_key]['last_event']?->event_rewards as $reward) {
                if ($reward->get('game_item_id') !== null) {
                    $itemIds[] = (int)$reward->get('game_item_id');
                }
            }
        }
        $itemIcons = $this->fetchTable('GameItems')->iconsOf($itemIds);

        // Sort tournaments: those with clan rewards first, ordered by ending earlier first.
        $sortFn = function (LiveTournament $a, LiveTournament $b) use ($site): int {
            $aHasReward = $a->rewardTiers() !== [] || !empty($site[$a->game_key]['tournament']?->prizeSelection());
            $bHasReward = $b->rewardTiers() !== [] || !empty($site[$b->game_key]['tournament']?->prizeSelection());

            if ($aHasReward !== $bHasReward) {
                return $aHasReward ? -1 : 1;
            }

            $aTime = $a->ends_at?->getTimestamp() ?? PHP_INT_MAX;
            $bTime = $b->ends_at?->getTimestamp() ?? PHP_INT_MAX;

            if ($aTime !== $bTime) {
                return $aTime <=> $bTime;
            }

            return ($a->starts_at?->getTimestamp() ?? PHP_INT_MAX) <=> ($b->starts_at?->getTimestamp() ?? PHP_INT_MAX);
        };

        usort($live['active'], $sortFn);
        usort($live['upcoming'], $sortFn);

        $this->set(compact('tournaments', 'lastResults', 'isAdmin', 'live', 'site', 'itemIcons'));
    }

    /**
     * Serve one event's own banner.
     *
     * Its own action rather than a data URI: the image is on the score page,
     * which every player loads constantly, and this way the browser caches it.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response
     */
    public function banner(?string $id = null): Response
    {
        $event = $this->Events->find()
            ->select(['id', 'banner_image', 'banner_mime', 'modified'])
            ->where(['Events.id' => $id])
            ->first();

        if ($event === null || empty($event->banner_image)) {
            // Not an error: an event without its own artwork uses the default,
            // and sending the caller there keeps the template free of branching.
            return $this->redirect(['action' => 'asset', EventAsset::SLUG_EVENT_LIVE]);
        }

        return $this->sendImage(
            $this->toBytes($event->banner_image),
            (string)($event->banner_mime ?: 'image/png')
        );
    }

    /**
     * Serve one of the two default banners.
     *
     * @param string|null $slug event-live or no-event.
     * @return \Cake\Http\Response
     */
    public function asset(?string $slug = null): Response
    {
        $slug = (string)$slug;
        if (!array_key_exists($slug, EventAssetsTable::defaultLabels())) {
            throw new NotFoundException(__('Unknown banner.'));
        }

        $assets = TableRegistry::getTableLocator()->get('EventAssets');
        $asset = $assets->find()->where(['slug' => $slug])->first();
        if ($asset === null) {
            throw new NotFoundException(__('This banner has not been set up yet.'));
        }

        return $this->sendImage($this->toBytes($asset->image), (string)$asset->mime);
    }

    /**
     * Administration list: every event, whatever its state.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function manage()
    {
        $this->requireAdmin();

        $this->paginate = [
            'limit' => 25,
            'finder' => 'withoutBanner',
            'order' => ['Events.event_number' => 'DESC'],
        ];

        $events = $this->paginate($this->Events);
        $nextNumber = $this->Events->nextEventNumber();

        $this->set(compact('events', 'nextNumber'));
    }

    /**
     * Create a clan event.
     *
     * Game tournaments are not created here: the EventUploader registers them
     * through the API together with their ranking (POST /api/v1/tournaments).
     *
     * @return \Cake\Http\Response|null|void Redirects on success.
     */
    public function add()
    {
        $this->requireAdmin();

        $event = $this->Events->newEmptyEntity();
        $event->set('criteria', Event::CRITERIA_CHEST_SCORE);
        $event->set('custom_metric', Event::METRIC_SCORE);

        if ($this->request->is('post')) {
            $event = $this->save($event);
            if ($event instanceof Response) {
                return $event;
            }
        }

        $this->set('nextNumber', $this->Events->nextEventNumber());
        $this->prepareForm($event);

        return $this->render('form');
    }

    /**
     * Edit an event.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response|null|void Redirects on success.
     */
    public function edit(?string $id = null)
    {
        $this->requireAdmin();

        $event = $this->Events->get($id, contain: ['EventChests', 'EventRewards']);

        if ($this->request->is(['patch', 'post', 'put'])) {
            $saved = $this->save($event);
            if ($saved instanceof Response) {
                return $saved;
            }
            $event = $saved;
        }

        $this->set('nextNumber', $event->event_number);
        $this->prepareForm($event);

        return $this->render('form');
    }

    /**
     * Close an event and freeze its standings.
     *
     * Runs automatically for the administrator who asks, rather than on a
     * schedule, because a snapshot taken before somebody fixes a misread chest
     * would preserve the mistake. See EventScoringService::finalize().
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response Redirects back.
     */
    public function finalize(?string $id = null): Response
    {
        $this->requireAdmin();
        $this->request->allowMethod(['post', 'put']);

        $event = $this->Events->get($id);

        if ($event->is_imported) {
            // A game tournament's result comes from its reviewed ranking, not
            // from collected chests.
            return $this->redirect(['action' => 'review', $event->id]);
        }

        // Only a closed window can be recorded. While an event is still running
        // its dashboard is live and any snapshot would be out of date the moment
        // the next chest is collected.
        if ($event->state === Event::STATE_SCHEDULED || $event->state === Event::STATE_RUNNING) {
            $this->Flash->warning(__('An event can only be closed once its end date has passed.'));

            return $this->redirect(['action' => 'manage']);
        }

        $recorded = (new EventScoringService())->finalize($event);

        $event->set('finalized_at', DateTime::now());
        if ($this->Events->save($event, ['checkRules' => false])) {
            $this->Flash->success(__(
                'Results for event #{0} were recorded: {1} player(s) ranked.',
                $event->event_number,
                $recorded
            ));
        } else {
            $this->Flash->error(__('The results could not be recorded. Please, try again.'));
        }

        return $this->redirect(['action' => 'view', $event->id]);
    }

    /**
     * Cancel an event, or bring a cancelled one back.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response Redirects back.
     */
    public function cancel(?string $id = null): Response
    {
        $this->requireAdmin();
        $this->request->allowMethod(['post', 'put']);

        $event = $this->Events->get($id);
        $reopening = $event->status === Event::STATUS_CANCELLED;
        $event->set('status', $reopening ? Event::STATUS_SCHEDULED : Event::STATUS_CANCELLED);

        // Rules are skipped deliberately: an event that has already run cannot
        // satisfy "the start date must be in the future", and cancelling one
        // must not depend on its window still being ahead of us.
        if ($this->Events->save($event, ['checkRules' => false])) {
            $this->Flash->success($reopening
                ? __('Event #{0} is active again.', $event->event_number)
                : __('Event #{0} was cancelled.', $event->event_number));
        } else {
            $this->Flash->error(__('The event could not be updated. Please, try again.'));
        }

        return $this->redirect(['action' => 'manage']);
    }

    /**
     * Delete an event and everything hanging off it.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response Redirects to the list.
     */
    public function delete(?string $id = null): Response
    {
        $this->requireAdmin();
        $this->request->allowMethod(['post', 'delete']);

        $event = $this->Events->get($id);
        if ($this->Events->delete($event)) {
            $this->Flash->success(__('Event #{0} was deleted.', $event->event_number));
        } else {
            $this->Flash->error(__('The event could not be deleted. Please, try again.'));
        }

        return $this->redirect(['action' => 'manage']);
    }

    /**
     * Replace the two default banners shown on the score page.
     *
     * @return \Cake\Http\Response|null|void Renders view
     */
    public function settings()
    {
        $this->requireAdmin();

        $assets = TableRegistry::getTableLocator()->get('EventAssets');

        if ($this->request->is(['post', 'put'])) {
            $changed = 0;
            $rejected = 0;
            foreach (array_keys(EventAssetsTable::defaultLabels()) as $slug) {
                $upload = $this->request->getData($slug);
                if (!$upload instanceof UploadedFileInterface || $upload->getError() === UPLOAD_ERR_NO_FILE) {
                    continue;
                }

                try {
                    [$bytes, $mime] = $this->readImageUpload($upload);
                } catch (BadRequestException $e) {
                    $this->Flash->error($e->getMessage());
                    $rejected++;
                    continue;
                }

                if ($assets->replaceImage($slug, $bytes, $mime)) {
                    $changed++;
                } else {
                    $this->Flash->error(__('The banner "{0}" could not be saved.', $slug));
                    $rejected++;
                }
            }

            if ($changed > 0) {
                $this->Flash->success(__('{0} banner(s) updated.', $changed));

                return $this->redirect(['action' => 'settings']);
            }

            if ($rejected === 0) {
                $this->Flash->warning(__('No image was chosen, so nothing changed.'));
            }
        }

        $current = $assets->find('withoutImage')->all()->indexBy('slug')->toArray();

        $this->set(compact('current'));
    }

    /**
     * Shared save path for add and edit.
     *
     * @param \App\Model\Entity\Event $event The event being written.
     * @return \Cake\Http\Response|\App\Model\Entity\Event A redirect on success, the patched entity otherwise.
     */
    private function save(Event $event): Response|Event
    {
        $data = $this->request->getData();
        $isNew = $event->isNew();

        $data['event_chests'] = $this->chestRows($data);
        unset($data['chest_ids'], $data['banner'], $data['remove_banner']);

        // Clearing the artwork is a checkbox on this same form rather than its
        // own action, so the two ways of changing a banner cannot be submitted
        // at once and leave the outcome to whichever ran last.
        $removeBanner = (bool)$this->request->getData('remove_banner');
        if ($removeBanner) {
            $data['banner_image'] = null;
            $data['banner_mime'] = null;
        }

        $banner = $this->request->getData('banner');
        if (
            !$removeBanner
            && $banner instanceof UploadedFileInterface
            && $banner->getError() !== UPLOAD_ERR_NO_FILE
        ) {
            try {
                [$bytes, $mime] = $this->readImageUpload($banner);
                $data['banner_image'] = $bytes;
                $data['banner_mime'] = $mime;
            } catch (BadRequestException $e) {
                $this->Flash->error($e->getMessage());
            }
        }

        if ($isNew) {
            $data['created_by'] = $this->currentUserId();
        }

        // The kind of an event never changes. A game tournament comes from the
        // EventUploader only, so this form cannot create one, nor turn a clan
        // event into one; a game tournament stays one whatever is posted.
        if (!$isNew && $event->is_imported) {
            $data['criteria'] = Event::CRITERIA_IMPORTED;
        } elseif (($data['criteria'] ?? null) === Event::CRITERIA_IMPORTED) {
            $this->Flash->error(__('Game events are created by the EventUploader, not by this form.'));

            return $this->redirect($isNew ? ['action' => 'manage'] : ['action' => 'edit', $event->id]);
        }

        // Once the result is recorded (a published tournament, a closed clan
        // event) the points are frozen. Rewards and goal can still change, and
        // are split again over the recorded standings.
        $recorded = !$isNew && $event->hasRecordedResult();

        $event = $this->Events->patchEntity($event, $data, [
            'associated' => ['EventChests', 'EventRewards'],
        ]);

        $allocations = null;
        try {
            $connection = $this->Events->getConnection();
            $saved = $connection->transactional(function () use ($event, $recorded, &$allocations): bool {
                if (!$this->Events->save($event)) {
                    return false;
                }
                if ($recorded) {
                    $allocations = (new EventPrizeService())->redistribute($event);
                    // The Silver not credited yet follows the new split.
                    (new \App\Service\TournamentPayoutService())->propose($event);
                }

                return true;
            });
        } catch (DomainException $e) {
            // Rolled back: start again from what is stored, not from entities
            // that were given ids the database no longer has.
            $this->Flash->error(__('The rewards were not saved: {0}', $e->getMessage()));

            return $this->redirect(['action' => 'edit', $event->id]);
        }

        if ($saved) {
            $this->Flash->success($isNew
                ? __('Event #{0} was created.', $event->event_number)
                : __('Event #{0} was saved.', $event->event_number));
            if ($allocations !== null) {
                $this->Flash->success(
                    __('The rewards and the goal were applied again to the recorded result; the points did not change.')
                );
            }

            // A game tournament has nothing to show until its ranking arrives:
            // its review page is where the administrator goes next.
            return $this->redirect(['action' => $event->is_imported ? 'review' : 'view', $event->id]);
        }

        $this->Flash->error(__('The event could not be saved. Please check the fields below.'));

        return $event;
    }

    /**
     * Turn the checked chest ids into association rows, snapshotting the source.
     *
     * @param array<string, mixed> $data Submitted form data.
     * @return list<array{standard_chest_id: int, source: string}>
     */
    private function chestRows(array $data): array
    {
        $ids = array_filter(array_map('intval', (array)($data['chest_ids'] ?? [])));
        if (!$ids) {
            return [];
        }

        $sources = TableRegistry::getTableLocator()->get('StandardChests')
            ->find('list', keyField: 'id', valueField: 'source')
            ->where(['id IN' => $ids])
            ->toArray();

        // Ranked by score, a chest without one would only add nothing.
        $unscored = [];
        if (($data['custom_metric'] ?? Event::METRIC_SCORE) !== Event::METRIC_COUNT) {
            $unscored = TableRegistry::getTableLocator()->get('StandardChests')
                ->find('list', keyField: 'id', valueField: 'id')
                ->where(['id IN' => $ids, 'score' => 0])
                ->toArray();
        }

        $rows = [];
        foreach ($ids as $id) {
            if (!isset($sources[$id]) || isset($unscored[$id])) {
                continue;
            }
            $rows[] = ['standard_chest_id' => $id, 'source' => $sources[$id]];
        }

        return $rows;
    }

    /**
     * Validate an uploaded image and return its bytes and mime type.
     *
     * The type comes from reading the file rather than from the browser's
     * Content-Type header, which the client controls.
     *
     * @param \Psr\Http\Message\UploadedFileInterface $file The upload.
     * @return array{0: string, 1: string} Bytes and mime type.
     * @throws \Cake\Http\Exception\BadRequestException When the file is unusable.
     */
    private function readImageUpload(UploadedFileInterface $file): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new BadRequestException(__('The image could not be uploaded. Please, try again.'));
        }

        $size = $file->getSize();
        if ($size !== null && $size > self::MAX_IMAGE_BYTES) {
            throw new BadRequestException(__(
                'The image is too large. The limit is {0} MB.',
                round(self::MAX_IMAGE_BYTES / 1048576, 1)
            ));
        }

        $bytes = (string)$file->getStream();
        if ($bytes === '') {
            throw new BadRequestException(__('The image is empty.'));
        }

        // Silenced deliberately: the bytes came from an upload, so a file that is
        // not an image at all is an expected input, not a programming error. The
        // false return below is what reports it.
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !isset(self::ALLOWED_IMAGE_TYPES[$info[2]])) {
            throw new BadRequestException(__('Use a PNG, JPEG, GIF or WebP image.'));
        }

        return [$bytes, self::ALLOWED_IMAGE_TYPES[$info[2]]];
    }

    /**
     * Send image bytes with caching headers.
     *
     * Cached publicly and briefly: the banner is on a public page and changes
     * only when an event starts, ends, or somebody uploads new artwork.
     *
     * @param string $bytes Raw image data.
     * @param string $mime Mime type.
     * @return \Cake\Http\Response
     */
    private function sendImage(string $bytes, string $mime): Response
    {
        return $this->response
            ->withType($mime)
            ->withHeader('Cache-Control', 'public, max-age=300')
            ->withStringBody($bytes);
    }

    /**
     * Blob columns come back as a stream on some drivers and a string on others.
     *
     * @param mixed $value The column value.
     * @return string
     */
    private function toBytes(mixed $value): string
    {
        if (is_resource($value)) {
            return (string)stream_get_contents($value);
        }

        return (string)$value;
    }

    /**
     * View variables every form render needs.
     *
     * @param \App\Model\Entity\Event $event The event being edited.
     * @return void
     */
    private function prepareForm(Event $event): void
    {
        // Every chest, the scored ones first: an event ranked by score offers only
        // those (the form hides the others), one ranked by number offers them all,
        // since a new event's chest arrives without a score.
        $chests = TableRegistry::getTableLocator()->get('StandardChests')->find();
        $chests = $chests
            ->orderBy([$chests->newExpr('score = 0'), 'monster' => 'DESC', 'score' => 'DESC', 'source' => 'ASC'])
            ->all()
            ->toList();

        $selectedChestIds = [];
        foreach ((array)$event->event_chests as $chest) {
            $selectedChestIds[] = (int)$chest->standard_chest_id;
        }

        $chestNames = $this->fetchTable('GameChestTypes')->namesFor($chests);

        $this->set(compact('event', 'chests', 'selectedChestIds', 'chestNames'));
        $this->set('criteriaOptions', Event::criteriaOptions());
        $this->set('criteriaHints', Event::criteriaHints());
        $this->set('ruleOptions', EventReward::ruleOptions());
        $this->set('remainderOptions', EventReward::remainderOptions());
    }

    /**
     * The published result of a game tournament as a CSV file: one line per
     * player with their place, guard level, points, goal, what they received of
     * each prize and their fine. Separated by semicolons, in UTF-8 with a BOM,
     * so a spreadsheet opens it in columns with its accents. Silver and fines
     * are in millions, as the clan bank keeps them.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response
     */
    public function export(?string $id = null): Response
    {
        $this->requireAdmin();
        /** @var \App\Model\Entity\Event $event */
        $event = $this->Events->find('withoutBanner')
            ->where(['Events.id' => (int)$id])
            ->contain(['EventRewards'])
            ->firstOrFail();
        if (!$event->is_imported || $event->published_at === null) {
            throw new NotFoundException(__('This event has no published result yet.'));
        }

        $result = (new EventImportService())->publishedResult($event);
        // A player may have several fines: the Silver ones still owed or paid are
        // added up, the chest ones are listed as goal increases.
        $fines = [];
        $fineStatus = \App\Model\Entity\EventFine::statusOptions();
        foreach ((new \App\Service\TournamentFineService())->finesOf($event) as $fine) {
            $key = mb_strtolower($fine->player);
            $fines[$key] ??= ['silver' => 0, 'chests' => [], 'status' => []];
            if ($fine->isChests()) {
                if ($fine->status !== \App\Model\Entity\EventFine::STATUS_WAIVED) {
                    $fines[$key]['chests'][] = '+' . \App\Service\ChestFineService::formatPercent($fine->percentValue()) . '%';
                }
            } elseif (in_array($fine->status, [\App\Model\Entity\EventFine::STATUS_PENDING, \App\Model\Entity\EventFine::STATUS_CHARGED, \App\Model\Entity\EventFine::STATUS_LOST], true)) {
                $fines[$key]['silver'] += (int)$fine->amount;
            }
            $fines[$key]['status'][] = $fineStatus[$fine->status] ?? $fine->status;
        }
        $byGuard = $event->goal()->isByGuard();

        $header = [__('Position'), __('Player'), __('Guard level'), __('Points'), __('Goal'), __('Reached (%)'), __('Goal met'), __('Takes part in the prize')];
        foreach ($result['rewards'] as $reward) {
            if (!$reward->get('is_silver')) {
                $header[] = $reward->item_name;
            } else {
                $header[] = in_array(mb_strtolower($reward->item_name), ['silver', mb_strtolower(__('Silver'))], true)
                    ? __('Silver (millions)')
                    : __('{0} (millions of Silver)', $reward->item_name);
            }
        }
        $header[] = __('Fine (millions of Silver)');
        $header[] = __('Weekly chest goal fine');
        $header[] = __('Fine status');

        $lines = [$header];
        foreach ($result['rows'] as $row) {
            $standing = $row['standing'];
            $goal = $standing->goal !== null ? (int)$standing->goal : null;
            $points = (int)$standing->points;
            $line = [
                (int)$standing->position,
                (string)$standing->player,
                $byGuard ? \App\Service\EventGoal::levelLabel((int)$standing->guard_level) : '',
                $points,
                $goal ?? '',
                $goal ? (int)floor(100 * min($points, $goal) / $goal) : '',
                $standing->goal_met === null ? '' : ($standing->goal_met ? __('Yes') : __('No')),
                $standing->eligible ? __('Yes') : __('No'),
            ];
            foreach ($result['rewards'] as $reward) {
                $line[] = (int)($row['amounts'][$reward->id] ?? 0);
            }
            $fine = $fines[mb_strtolower((string)$standing->player)] ?? null;
            $line[] = $fine && $fine['silver'] > 0 ? $fine['silver'] : '';
            $line[] = $fine ? implode(' ', $fine['chests']) : '';
            $line[] = $fine ? implode(', ', array_unique($fine['status'])) : '';
            $lines[] = $line;
        }

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($lines as $line) {
            fputcsv($out, $line, ';', '"', '');
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);

        $slug = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)\Cake\Utility\Text::transliterate((string)$event->name)), '-')) ?: 'event';
        $file = sprintf('%s-%s.csv', $slug, $event->ends_at?->format('Y-m-d') ?? $event->id);

        return $this->response
            ->withType('csv')
            ->withCharset('UTF-8')
            ->withDownload($file)
            ->withStringBody($csv);
    }

    /**
     * A game tournament's page: its published result with every player's share.
     *
     * Until the result is published the page does not exist for players, only
     * for administrators, who are sent to the review instead.
     *
     * @param \App\Model\Entity\Event $event The event, rewards loaded.
     * @return \Cake\Http\Response|null
     */
    private function viewImported(Event $event): ?Response
    {
        if ($event->published_at === null) {
            if ($this->isAdmin()) {
                return $this->redirect(['action' => 'review', $event->id]);
            }
            throw new NotFoundException(__('This event has no published result yet.'));
        }

        $result = (new EventImportService())->publishedResult($event);
        $isAdmin = $this->isAdmin();
        // Fines and Silver prizes move the clan bank, so bankers run them too.
        $canManageBank = $this->canManageBank();
        if ($canManageBank) {
            $fineService = new \App\Service\TournamentFineService();
            $this->set('fines', $fineService->finesOf($event));
            $this->set('fineRule', $fineService->ruleFor($event));
            $this->set('finePlayers', $fineService->finablePlayers($event));
            $chestFines = new \App\Service\ChestFineService();
            $this->set('fineTargets', $chestFines->targetOptions());
            $this->set('fineCycle', $chestFines->nextCycleStart()?->format('d/m/Y'));
            $this->set('payouts', (new \App\Service\TournamentPayoutService())->payoutsOf($event));
        }

        $this->set('cakelte_theme', [
            'sidebar' => ['enable' => false],
            'navbar' => ['enable' => true],
        ]);
        $this->set(compact('event', 'result', 'isAdmin', 'canManageBank'));

        return $this->render('view_imported');
    }

    /**
     * Review a game tournament's uploaded ranking, and publish it.
     *
     * GET shows the current draft (or the published import) with each player's
     * share of every reward. POST does one of:
     * - `intent=save`: store the corrections made in the table
     * - `intent=publish`: store them and publish the result
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response|null|void
     */
    public function review(?string $id = null)
    {
        $this->requireAdmin();

        $event = $this->Events->find('withoutBanner')
            ->where(['Events.id' => $id])
            ->contain(['EventRewards', 'GameTournaments' => ['fields' => ['id', 'game_type', 'name', 'display_name', 'duration_days', 'image_mime', 'modified']]])
            ->firstOrFail();

        if (!$event->is_imported) {
            $this->Flash->warning(__('Only game tournaments have a ranking to review.'));

            return $this->redirect(['action' => 'view', $event->id]);
        }

        $service = new EventImportService();
        $imports = $this->fetchTable('EventImports');

        if ($this->request->is(['post', 'put'])) {
            $intent = (string)$this->request->getData('intent');

            if ($intent === 'dates') {
                $this->saveDates($event);

                return $this->redirect(['action' => 'review', $event->id]);
            }

            $import = $imports->current($event->id);
            if ($import === null || $import->status !== EventImport::STATUS_DRAFT) {
                $this->Flash->warning(__('There is no draft ranking to change.'));

                return $this->redirect(['action' => 'review', $event->id]);
            }

            try {
                $changed = $service->applyReview($import, (array)$this->request->getData('rows'));
                if ($intent === 'publish') {
                    $recorded = $service->publish($event, $imports->current($event->id));
                    $this->Flash->success(__('The result of event #{0} was published: {1} player(s).', $event->event_number, $recorded));

                    return $this->redirect(['action' => 'view', $event->id]);
                }
                $this->Flash->success(__('{0} change(s) saved. The shares below are recalculated.', $changed));
            } catch (DomainException $e) {
                $this->Flash->error($e->getMessage());
            }

            return $this->redirect(['action' => 'review', $event->id]);
        }

        $import = $imports->current($event->id);
        $preview = $import !== null ? $service->preview($event, $import) : null;

        $history = $imports->find()
            ->where(['EventImports.event_id' => $event->id])
            ->contain(['Users'])
            ->orderBy(['EventImports.id' => 'DESC'])
            ->limit(10)
            ->all()
            ->toList();

        $members = [];
        foreach ($this->fetchTable('Members')->find()->select(['id', 'player', 'administrative_account'])->orderBy(['player' => 'ASC'])->all() as $member) {
            $members[$member->id] = $member->player . ($member->administrative_account ? ' (' . __('administrative') . ')' : '');
        }

        $this->set(compact('event', 'import', 'preview', 'history', 'members'));
    }

    /**
     * Take a published result down so the ranking can be corrected.
     *
     * @param string|null $id Event id.
     * @return \Cake\Http\Response
     */
    public function unpublish(?string $id = null): Response
    {
        $this->requireAdmin();
        $this->request->allowMethod(['post']);

        $event = $this->Events->get($id);
        if (!$event->is_imported || $event->published_at === null) {
            $this->Flash->warning(__('This event has no published result.'));

            return $this->redirect(['action' => 'manage']);
        }

        (new EventImportService())->unpublish($event);
        $this->Flash->success(__('The result of event #{0} is a draft again and no longer public.', $event->event_number));

        return $this->redirect(['action' => 'review', $event->id]);
    }

    /**
     * Change when a game tournament ran. The game only reports the end; the
     * start is estimated from the catalogue's duration and corrected here.
     *
     * @param \App\Model\Entity\Event $event The event.
     * @return void
     */
    private function saveDates(Event $event): void
    {
        $data = [
            'starts_at' => (string)$this->request->getData('starts_at'),
            'ends_at' => (string)$this->request->getData('ends_at'),
        ];
        $events = $this->Events;
        $entity = $events->patchEntity($events->get($event->id), $data, ['fields' => ['starts_at', 'ends_at']]);

        if ($events->save($entity, ['allowNoRewards' => true])) {
            $this->Flash->success(__('The dates of event #{0} were saved.', $event->event_number));

            return;
        }

        $this->Flash->error(__('The dates were not saved: {0}', implode(' ', array_values(Hash::flatten($entity->getErrors())))));
    }
}
