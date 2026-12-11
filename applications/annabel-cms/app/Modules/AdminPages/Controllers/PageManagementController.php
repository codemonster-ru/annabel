<?php

namespace Codemonster\Cms\Modules\AdminPages\Controllers;

use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\AdminPages\Services\PageContentHistory;
use Codemonster\Cms\Modules\AdminPages\Services\PageDraftStore;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Modules\Auth\Services\AccessState;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Settings\Services\SiteCalendar;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\FailureDiagnostics;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Cms\Support\Publications\PublicationStore;
use Codemonster\Cms\Support\Publications\PublicationValidation;
use Codemonster\Cms\Support\WriteRevision;
use Codemonster\DateTime\DateTime;
use Codemonster\DateTime\InvalidDateTimeException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Validation\Validator;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * @phpstan-import-type Publication from PublicationStore
 * @phpstan-import-type Draft from PageDraftStore
 */
class PageManagementController
{
    private const TABLE_KEY = 'pages';

    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    /** @var list<string> */
    private const ALL_COLUMNS = ['actions', 'id', 'title', 'slug', 'is_active', 'sort_order', 'created_at', 'updated_at'];

    /** @var list<string> */
    private const DEFAULT_COLUMNS = ['actions', 'id', 'title', 'slug', 'is_active', 'sort_order', 'created_at', 'updated_at'];

    private const DEFAULT_PER_PAGE = 10;

    /** @var list<int> */
    private const PER_PAGE_OPTIONS = [10, 25, 50];

    public function __construct(
        private AdminScreenRendererInterface $admin,
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private Validator $validator,
        private ClockInterface $clock,
        private PublicationStore $publications,
        private SiteSettings $settings,
        private PageDraftStore $drafts,
        private PageContentHistory $history,
    ) {
    }

    public function index(): Response
    {
        return $this->admin->renderAuthenticated('admin.pages');
    }

    public function create(): Response
    {
        return $this->admin->renderAuthenticated('admin.pages', 'admin.pages', 'New page');
    }

    public function edit(string $id): Response
    {
        $page = Page::find($id);

        if (!$page instanceof Page) {
            abort(404);
        }

        $user = $this->users->current();

        if ($user === null || $this->authorization->denies($user, 'pages.update', $page)) {
            abort(403);
        }

        return $this->admin->renderAuthenticated('admin.pages', 'admin.pages', 'Edit page');
    }

    public function data(Request $request): Response
    {
        $query = Page::query();
        $builder = $query->getBuilder();
        $kind = $request->query('kind');
        if (in_array($kind, ['page', 'publications', ...PublicationStore::KINDS], true)) {
            $builder->select('pages.*')->leftJoin('page_publications', 'page_publications.page_id', '=', 'pages.id');
            match ($kind) {
                'page' => $builder->whereNull('page_publications.page_id'),
                'publications' => $builder->whereNotNull('page_publications.page_id'),
                default => $builder->where('page_publications.kind', $kind),
            };
        }
        $builder->orderBy('pages.sort_order', 'asc')->orderBy('pages.title', 'asc')->orderBy('pages.id', 'asc');
        $page = $this->positiveInteger($request->query('page'), 1);
        $perPage = $this->positiveInteger($request->query('per_page'), self::DEFAULT_PER_PAGE);

        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $pagination = $query->paginate($perPage, $page);
        $ids = [];
        $pages = [];
        foreach ($pagination['data'] as $item) {
            if ($item->id !== null) {
                $ids[] = $item->id;
            }
        }
        $publications = $this->publications->forPages($ids);
        $calendar = $this->settings->calendar();
        foreach ($pagination['data'] as $item) {
            $pages[] = $this->payload($item, $publications[$item->id ?? ''] ?? null, $calendar);
        }

        return Response::json([
            'data' => $pages,
            'total' => $pagination['total'],
            'current_page' => $pagination['current_page'],
            'per_page' => $pagination['per_page'],
            'calendar' => $calendar->payload(),
            'csrf_token' => csrf_token(),
            'visible_columns' => $this->visibleColumns(),
        ]);
    }

    public function updatePreferences(Request $request): Response
    {
        $user = $this->users->current();

        if ($user === null) {
            return Response::json(['message' => 'Unauthenticated'], 401);
        }

        $value = $request->input('visible_columns');
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        $columns = is_array($value) ? $value : [];
        $columns = array_values(array_unique(array_filter(
            $columns,
            static fn (mixed $column): bool => is_string($column) && in_array($column, self::ALL_COLUMNS, true),
        )));

        if (!in_array('actions', $columns, true)) {
            array_unshift($columns, 'actions');
        }

        $now = DateTime::now($this->clock, 'UTC')->format(DateTime::DATABASE_FORMAT);
        $preferences = db()->table('admin_table_preferences')
            ->where('user_id', $user->id)
            ->where('table_key', self::TABLE_KEY)
            ->first();

        if ($preferences) {
            db()->table('admin_table_preferences')
                ->where('id', $preferences['id'])
                ->update([
                    'visible_columns' => json_encode($columns, JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ]);
        } else {
            db()->table('admin_table_preferences')->insert([
                'user_id' => $user->id,
                'table_key' => self::TABLE_KEY,
                'visible_columns' => json_encode($columns, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return Response::json(['visible_columns' => $columns]);
    }

    public function showData(string $id): Response
    {
        $page = Page::find($id);

        if (!$page instanceof Page) {
            return Response::json(['message' => 'Page not found.'], 404);
        }

        $user = $this->users->current();

        if ($user === null || $this->authorization->denies($user, 'pages.update', $page)) {
            return Response::json(['message' => 'Forbidden'], 403);
        }

        $calendar = $this->settings->calendar();

        return Response::json($this->editorPayload($page, $calendar) + [
            'owner_options' => $this->authorization->allows($user, 'pages.assign_owner', $page)
                ? $this->ownerOptions()
                : [],
            'csrf_token' => csrf_token(),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request): Response
    {
        if ($this->hasPublication($request)) {
            return $this->writePage($request, null);
        }

        return db()->transaction(fn (): Response => $this->save($request, new Page()));
    }

    public function update(Request $request, string $id): Response
    {
        return $this->writePage($request, $id);
    }

    public function destroy(Request $request, string $id): Response
    {
        $page = Page::find($id);

        if (!$page instanceof Page) {
            return Response::json(['message' => 'Page not found.'], 404);
        }

        $user = $this->users->current();

        if ($user === null || $this->authorization->denies($user, 'pages.delete', $page)) {
            return Response::json(['message' => 'Forbidden'], 403);
        }

        $revision = WriteRevision::expected($request);
        if ($revision === null) {
            return WriteRevision::required();
        }
        if ($revision !== $page->revision
            || db()->table('pages')->where('id', $id)->where('revision', $revision)->delete() !== 1
        ) {
            return WriteRevision::conflict();
        }

        return Response::json(['message' => 'Page deleted successfully.']);
    }

    public function componentOptions(): Response
    {
        $user = $this->users->current();
        if ($user === null) {
            return Response::json(['message' => 'Unauthenticated'], 401);
        }
        $calendar = $this->settings->calendar();
        try {
            $options = ComponentRegistry::active(app(ModuleManager::class))->editor(InterfaceLocale::admin($user->adminLocale));
        } catch (ComponentFailure $error) {
            return $this->componentError($error, $calendar);
        }

        return Response::json(
            [
                'definitions' => $options,
                'preview' => config('cms.content_preview_qualified') === true,
                'calendar' => $calendar->payload(),
            ],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    public function storeStructured(Request $request): Response
    {
        return $this->writeStructured($request, null);
    }

    public function updateStructured(Request $request, string $id): Response
    {
        return $this->writeStructured($request, $id);
    }

    private function writeStructured(Request $request, ?string $id): Response
    {
        $raw = $request->input('content_document');
        if (!is_string($raw)) {
            return $this->componentError(new ComponentFailure('document_required'));
        }

        return $this->writePage($request, $id, $raw);
    }

    public function draftAction(Request $request, string $id, string $action): Response
    {
        if (!$this->sameOrigin($request)) {
            return Response::json(['message' => 'You cannot make this change.'], 403);
        }

        return app(AccessTransaction::class)->run(function () use ($request, $id, $action): Response {
            $actor = $this->users->current(forceRefresh: true);
            $page = Page::find($id);
            if (!$page instanceof Page) {
                return Response::json(['message' => 'Page not found.'], 404);
            }
            if ($actor === null || $this->authorization->denies($actor, 'admin.access')
                || $this->authorization->denies($actor, 'pages.update', $page)
                || ($action !== 'discard' && $this->authorization->denies($actor, 'pages.publish', $page))
            ) {
                return Response::json(['message' => 'Forbidden'], 403);
            }
            $revision = WriteRevision::expected($request);
            if ($revision === null) {
                return WriteRevision::required();
            }
            $draft = $this->drafts->find($id);
            if ($revision !== $page->revision || ($draft !== null && $draft['revision'] !== $revision)) {
                return WriteRevision::conflict();
            }
            if ($draft === null) {
                return Response::json(['message' => 'Page draft not found.', 'code' => 'page_draft_missing'], 404);
            }

            return match ($action) {
                'publish' => $this->promoteDraft($page, $draft, $actor),
                'schedule' => $this->scheduleDraft($request, $page, $draft, $actor),
                'discard' => $this->discardDraft($page, $draft),
                default => Response::json(['message' => 'Page draft action not found.'], 404),
            };
        });
    }

    public function history(Request $request, string $id, ?string $entry = null): Response
    {
        $page = Page::find($id);
        if (!$page instanceof Page) {
            return Response::json(['message' => 'Page not found.'], 404, self::PRIVATE_HEADERS);
        }
        $user = $this->users->current(forceRefresh: true);
        if ($user === null || $this->authorization->denies($user, 'admin.access')
            || $this->authorization->denies($user, 'pages.update', $page)
        ) {
            return Response::json(['message' => 'Forbidden'], 403, self::PRIVATE_HEADERS);
        }

        $calendar = $this->settings->calendar();
        if ($entry === null) {
            return Response::json(
                $this->history->list($page, $this->positiveInteger($request->query('page'), 1), $calendar),
                headers: self::PRIVATE_HEADERS,
            );
        }
        $record = $this->history->find($page, $entry);

        return $record === null
            ? $this->missingRevision()
            : Response::json(['item' => $this->history->preview($record, $calendar)], headers: self::PRIVATE_HEADERS);
    }

    public function restoreRevision(Request $request, string $id, string $entry): Response
    {
        if (!$this->sameOrigin($request)) {
            return Response::json(['message' => 'You cannot make this change.'], 403, self::PRIVATE_HEADERS);
        }

        $response = app(AccessTransaction::class)->run(function () use ($request, $id, $entry): Response {
            $user = $this->users->current(forceRefresh: true);
            $page = Page::find($id);
            if (!$page instanceof Page) {
                return Response::json(['message' => 'Page not found.'], 404);
            }
            if ($user === null || $this->authorization->denies($user, 'admin.access')
                || $this->authorization->denies($user, 'pages.update', $page)
            ) {
                return Response::json(['message' => 'Forbidden'], 403);
            }
            $revision = WriteRevision::expected($request);
            if ($revision === null) {
                return WriteRevision::required();
            }
            if ($revision !== $page->revision) {
                return WriteRevision::conflict();
            }
            $record = $this->history->find($page, $entry);
            if ($record === null) {
                return $this->missingRevision();
            }
            $pending = $this->drafts->find($id);
            $document = $record['content_document'];
            if ($document === null && ($page->content_document !== null || isset($pending['attributes']['content_document']))) {
                if (strlen($record['content']) > ComponentDocument::MAX_BYTES) {
                    return $this->invalid('content_document', 'The text in this revision is too long for the block editor.');
                }
                $document = $this->restoredTextDocument($record['content']);
            }
            $window = static fn (?\DateTimeInterface $value): string => $value === null ? ''
                : DateTime::fromInterface($value)->toTimezone('UTC')->format('Y-m-d\TH:i:s.v\Z');
            $body = [
                'revision' => $revision,
                'slug' => $record['slug'],
                'title' => $record['title'],
                'sort_order' => $record['sort_order'],
                'meta_title' => $record['meta_title'],
                'meta_description' => $record['meta_description'],
                'content' => $record['content'],
                'publication' => $record['publication'],
                'is_active' => $page->is_active ? '1' : '0',
                'active_from' => $window($page->active_from),
                'active_until' => $window($page->active_until),
                'owner_id' => '',
                'convert_legacy' => '1',
            ];
            $input = new Request('POST', '/', body: $body, headers: ['Origin' => $request->header('Origin')]);

            return $this->save($input, $page, $document, $user, restoring: true);
        });

        return $response->withHeaders(self::PRIVATE_HEADERS);
    }

    private function missingRevision(): Response
    {
        return Response::json(['message' => 'Page content revision not found.', 'code' => 'page_history_missing'], 404, self::PRIVATE_HEADERS);
    }

    private function restoredTextDocument(string $content): string
    {
        $id = bin2hex(random_bytes(16));
        $id[12] = '4';
        $id[16] = '8';
        $uuid = substr($id, 0, 8) . '-' . substr($id, 8, 4) . '-' . substr($id, 12, 4) . '-' . substr($id, 16, 4) . '-' . substr($id, 20);

        return ComponentDocument::encode(['version' => 1, 'blocks' => [[
            'id' => $uuid,
            'type' => 'annabel/plain-text',
            'schemaVersion' => 1,
            'data' => ['text' => $content],
            'settings' => (object) [],
        ]]]);
    }

    /** Invoked by the installed CMS scheduler with the deployment's writer gate held open. */
    public function publishDue(): void
    {
        foreach ($this->drafts->due($this->nowUtc()) as $due) {
            app(AccessTransaction::class)->run(function () use ($due): void {
                $id = (string) $due['page_id'];
                $page = Page::find($id);
                $draft = $this->drafts->find($id);
                if (!$page instanceof Page || $draft === null || $draft['scheduled_at'] === null
                    || $draft['scheduled_at'] > $this->nowUtc() || $draft['revision'] !== $page->revision
                    || $draft['revision'] !== (int) $due['revision']
                ) {
                    return;
                }
                $account = $draft['scheduled_by'] === null ? null : User::find($draft['scheduled_by']);
                $actor = $account === null ? null : app(AccessState::class)->identity($account);
                if ($actor === null || $actor->temporaryPassword || $this->authorization->denies($actor, 'admin.access')
                    || $this->authorization->denies($actor, 'pages.update', $page)
                    || $this->authorization->denies($actor, 'pages.publish', $page)
                ) {
                    $this->unscheduleDraft($page, 'publication_forbidden');

                    return;
                }
                if (!$this->availableAt($draft['attributes'], $this->nowUtc())) {
                    $this->unscheduleDraft($page, 'publication_window_closed');

                    return;
                }
                $result = $this->promoteDraft($page, $draft, $actor, scheduled: true);
                if (in_array($result->getStatusCode(), [403, 409, 422], true)) {
                    $this->unscheduleDraft($page, 'publication_conflict');
                }
            });
        }
    }

    /** @param Draft $draft */
    private function promoteDraft(Page $page, array $draft, AuthenticatedUser $actor, bool $scheduled = false): Response
    {
        $body = $draft['attributes'];
        foreach (['active_from', 'active_until'] as $field) {
            $value = $body[$field];
            $body[$field] = is_string($value) ? DateTime::parse($value)->format('Y-m-d\TH:i:s.v\Z') : '';
        }
        $body['revision'] = $page->revision;
        $body['publication'] = $draft['publication'];
        $document = $body['content_document'];
        unset($body['content_document']);
        if (is_string($document) && $page->content_document === null) {
            // Validate the exact legacy conversion against the original live text again.
            $body['convert_legacy'] = '1';
        }

        return $this->save(new Request('POST', '/', body: $body), $page, $document, $actor, promoting: true, scheduled: $scheduled);
    }

    /** @param Draft $draft */
    private function scheduleDraft(Request $request, Page $page, array $draft, AuthenticatedUser $actor): Response
    {
        $calendar = $this->settings->calendar();
        $value = $request->input('publish_at');
        if (is_string($value) && SiteCalendar::isLocalMinute($value) && $request->input('schedule_timezone') !== $calendar->timezone) {
            return $this->invalid('schedule_timezone', 'Reload the schedule to use the current site time zone.');
        }
        $at = is_string($value) ? $this->toUtc($value, $calendar) : null;
        if ($at === null || $at <= $this->nowUtc()) {
            return $this->invalid('publish_at', 'Choose a future, unambiguous date and time.');
        }
        if (!$this->availableAt($draft['attributes'], $at)) {
            return $this->invalid('publish_at', 'Choose a date and time inside the publication window of the active draft.');
        }
        if (!$this->drafts->advance($page)) {
            return WriteRevision::conflict();
        }
        $this->drafts->schedule($page, $at, $actor->id);

        return $this->draftResponse($page, $calendar, 'Page draft scheduled successfully.');
    }

    /** @param array<string,mixed> $fields */
    private function availableAt(array $fields, string $at): bool
    {
        return (bool) $fields['is_active']
            && ($fields['active_from'] === null || $fields['active_from'] <= $at)
            && ($fields['active_until'] === null || $fields['active_until'] >= $at);
    }

    /** @param Draft $draft */
    private function discardDraft(Page $page, array $draft): Response
    {
        $previous = clone $page;
        if (!$this->drafts->advance($page)) {
            return WriteRevision::conflict();
        }
        $id = $page->id ?? throw new RuntimeException('A draft requires a persisted page.');
        $this->history->captureBaseline($previous, $this->publications->find($id), $draft, $this->historyState($previous));
        $this->drafts->discard($page);

        return $this->draftResponse($page, $this->settings->calendar(), 'Page draft discarded successfully.');
    }

    private function unscheduleDraft(Page $page, string $error): void
    {
        if ($this->drafts->advance($page)) {
            $this->drafts->schedule($page, null, null, $error);
        }
    }

    private function hasLiveVersion(Page $page): bool
    {
        $start = $this->databaseDate($page->active_from);

        return $page->id !== null && $page->is_active && ($start === null || $start <= $this->nowUtc());
    }

    private function historyState(Page $page): string
    {
        return $this->hasLiveVersion($page) ? 'published' : 'unpublished';
    }

    private function sameOrigin(Request $request): bool
    {
        $origin = Ingress::authority(config('cms.origin'));

        return $origin !== null && Ingress::authority($request->header('Origin')) === $origin;
    }

    private function nowUtc(): string
    {
        return DateTime::now($this->clock, 'UTC')->format(DateTime::DATABASE_FORMAT);
    }

    private function draftResponse(Page $page, SiteCalendar $calendar, string $message): Response
    {
        return Response::json(
            $this->editorPayload($page, $calendar) + ['message' => $message],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    /** @return array<string,mixed> */
    private function editorPayload(Page $page, SiteCalendar $calendar): array
    {
        $id = $page->id ?? throw new RuntimeException('An editor response requires a persisted page.');
        $pending = $this->drafts->find($id);
        $pagePayload = $this->editorPage($page, $calendar, $this->publications->find($id));
        $draft = null;
        // A concurrent save may change the private edition after this viewer's Page read.
        if ($pending !== null && $pending['revision'] === $page->revision) {
            $editor = clone $page;
            $editor->fill($pending['attributes']);
            $metadata = $pending['publication'];
            $date = $pending['scheduled_at'] === null ? null : DateTime::parse($pending['scheduled_at']);
            $draft = $this->editorPage($editor, $calendar, $metadata === null ? null : $metadata + [
                'categories' => $this->drafts->categories($metadata['category_ids']),
            ]) + [
                'scheduled_at' => $date?->format(DATE_ATOM),
                'scheduled_wall' => $calendar->wallMinute($date?->toNative()),
                'scheduled_display' => $date === null ? null : $calendar->format($date),
                'schedule_error' => $pending['schedule_error'],
            ];
            $pagePayload['has_live_version'] = $draft['has_live_version'] = true;
        }

        return ['page' => $pagePayload, 'draft' => $draft, 'calendar' => $calendar->payload()];
    }

    private function hasPublication(Request $request): bool
    {
        return array_key_exists('publication', $request->input());
    }

    private function writePage(Request $request, ?string $id, ?string $structured = null): Response
    {
        if ($this->hasPublication($request) && !$this->sameOrigin($request)) {
            return Response::json(['message' => 'You cannot make this change.'], 403);
        }

        return app(AccessTransaction::class)->run(function () use ($request, $id, $structured): Response {
            $user = $this->users->current(forceRefresh: true);
            if ($user === null || $this->authorization->denies($user, 'admin.access')) {
                return Response::json(['message' => 'Forbidden'], 403);
            }
            $page = $id === null ? new Page() : Page::find($id);
            if (!$page instanceof Page) {
                return Response::json(['message' => 'Page not found.'], 404);
            }
            $allowed = $id === null ? $this->authorization->allows($user, 'pages.create')
                : $this->authorization->allows($user, 'pages.update', $page);
            if (!$allowed) {
                return Response::json(['message' => 'Forbidden'], 403);
            }

            return $this->save($request, $page, $structured, $user);
        });
    }

    private function save(
        Request $request,
        Page $page,
        ?string $structured = null,
        ?AuthenticatedUser $user = null,
        bool $promoting = false,
        bool $scheduled = false,
        bool $restoring = false,
    ): Response {
        $user ??= $this->users->current();
        if ($user === null) {
            return Response::json(['message' => 'Unauthenticated'], 401);
        }

        $isNew = $page->id === null;
        $revision = WriteRevision::expected($request);
        if (!$isNew && $revision === null) {
            return WriteRevision::required();
        }
        if (!$isNew && $revision !== $page->revision) {
            return WriteRevision::conflict();
        }

        $previousDraft = $page->id === null ? null : $this->drafts->find($page->id);
        $pending = $promoting ? null : $previousDraft;
        $draftOnly = !$promoting && ($pending !== null || $this->hasLiveVersion($page) || ($restoring && $page->is_active));
        if ($draftOnly && !$this->sameOrigin($request)) {
            return Response::json(['message' => 'You cannot make this change.'], 403);
        }
        if ($pending !== null && $pending['revision'] !== $page->revision) {
            return WriteRevision::conflict();
        }

        $pendingDocument = $pending['attributes']['content_document'] ?? null;
        if ($structured === null && ($page->content_document !== null || $pendingDocument !== null || $request->input('content_document') !== null)) {
            return Response::json(['message' => 'Reload the structured page editor.', 'code' => 'content_mode_conflict'], 409);
        }

        $publicationRequested = $this->hasPublication($request);
        $previousPublication = $page->id === null ? null : $this->publications->find($page->id);
        try {
            $publication = $publicationRequested
                ? $this->publications->decode($request->input('publication'))
                : ($pending === null ? $previousPublication : $pending['publication']);
        } catch (PublicationValidation $error) {
            return $this->invalid($error->field, $error->getMessage());
        }

        $document = null;
        $projection = null;
        $currentMedia = $previousMedia = [];
        if ($structured !== null) {
            try {
                $registry = ComponentRegistry::active(app(ModuleManager::class));
                $document = ComponentDocument::validate($structured, $registry);
                $projection = ComponentDocument::projection($document, $registry);
                $currentMedia = MediaLibrary::references($document);
                if ($page->content_document !== null) {
                    $previous = ComponentDocument::persisted($page->content_document, $page->content, $registry);
                    $previousMedia = MediaLibrary::references($previous);
                    $types = array_column($previous->blocks, 'type', 'id');
                    foreach ($document->blocks as $block) {
                        if (isset($types[$block->id]) && $types[$block->id] !== $block->type) {
                            throw new ComponentFailure('instance_type_changed', 'content_document.blocks.' . $block->id);
                        }
                    }
                } elseif (!$isNew && (($pendingDocument === null && $request->input('convert_legacy') !== '1') || count($document->blocks) !== 1
                    || $document->blocks[0]->type !== 'annabel/plain-text' || $projection !== $page->content)
                ) {
                    throw new ComponentFailure('legacy_conversion_requires_original_text');
                }
            } catch (ComponentFailure $error) {
                if ($restoring && $error->getMessage() === 'legacy_conversion_requires_original_text') {
                    return $this->invalid('content_document', 'Finish or discard the current conversion before restoring different legacy text.');
                }
                if ($restoring && $error->getMessage() === 'component_definition_unavailable') {
                    return $this->invalid('content_document', 'A component needed for this revision is unavailable. Ask an administrator to enable it.');
                }

                return $this->componentError($error);
            }
        }
        $cover = $publication['cover_media_id'] ?? null;
        $previousCover = $previousPublication['cover_media_id'] ?? null;
        if ($cover !== null && !in_array($cover, $currentMedia, true)) {
            $currentMedia[] = $cover;
        }
        if ($previousCover !== null && !in_array($previousCover, $previousMedia, true)) {
            $previousMedia[] = $previousCover;
        }
        $attached = array_values(array_diff($currentMedia, $previousMedia));
        $detached = array_values(array_diff($previousMedia, $currentMedia));
        $addingCover = $cover !== null && $cover !== $previousCover;

        $from = $request->input('active_from') ?? '';
        $until = $request->input('active_until') ?? '';
        $validated = $this->validator->validateOrFail([
            'slug' => Page::normalizeSlug((string) $request->input('slug')),
            'title' => trim((string) $request->input('title')),
            'sort_order' => $request->input('sort_order'),
            'meta_title' => trim((string) $request->input('meta_title')),
            'meta_description' => trim((string) $request->input('meta_description')),
            'content' => $structured === null ? trim((string) $request->input('content')) : '',
            'active_from' => is_string($from) ? trim($from) : $from,
            'active_until' => is_string($until) ? trim($until) : $until,
        ], [
            'slug' => 'required|string|max:120',
            'title' => 'required|string|max:255',
            'sort_order' => 'nullable|integer|min:1|max:1000000',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:255',
            'content' => $structured === null ? 'required|string' : 'string',
            'active_from' => 'nullable|string',
            'active_until' => 'nullable|string',
        ]);

        $calendar = $this->settings->calendar();
        $fromIsLocal = SiteCalendar::isLocalMinute($validated['active_from']);
        $untilIsLocal = SiteCalendar::isLocalMinute($validated['active_until']);
        if (($fromIsLocal || $untilIsLocal) && $request->input('schedule_timezone') !== $calendar->timezone) {
            return $this->invalid('schedule_timezone', 'Reload the schedule to use the current site time zone.');
        }

        $activeFrom = $this->toUtc($validated['active_from'], $calendar);
        $activeUntil = $this->toUtc($validated['active_until'], $calendar);

        if ($validated['active_from'] !== '' && $activeFrom === null) {
            return $this->invalid('active_from', $fromIsLocal
                ? 'Choose a valid, unambiguous date and time in the site time zone.'
                : 'The active from date must be a valid date and time.');
        }

        if ($validated['active_until'] !== '' && $activeUntil === null) {
            return $this->invalid('active_until', $untilIsLocal
                ? 'Choose a valid, unambiguous date and time in the site time zone.'
                : 'The active until date must be a valid date and time.');
        }

        if ($activeFrom !== null && $activeUntil !== null && $activeUntil <= $activeFrom) {
            return $this->invalid('active_until', 'The active until date must be after the active from date.');
        }

        if (!Page::validSlug($validated['slug'])) {
            return $this->invalid('slug', 'The slug may contain only lowercase Latin letters, numbers, and hyphens.');
        }

        $duplicate = Page::query()
            ->where('slug', $validated['slug'])
            ->where('id', '!=', $page->id ?? 0)
            ->first();

        if ($duplicate instanceof Page) {
            return $this->invalid('slug', 'This slug is already in use.');
        }

        $isActive = in_array((string) $request->input('is_active'), ['1', 'true', 'on'], true);
        $currentOwnerId = $page->owner_id ?? ($draftOnly || $promoting || $restoring ? null : $user->id);
        $requestedOwnerId = $request->input('owner_id') ?? $pending['attributes']['owner_id'] ?? null;

        if ($requestedOwnerId !== null && $requestedOwnerId !== '') {
            if ((!is_int($requestedOwnerId) && !is_string($requestedOwnerId))
                || preg_match('/\A[1-9]\d*\z/', (string) $requestedOwnerId) !== 1
                || !User::find($requestedOwnerId) instanceof User
            ) {
                return $this->invalid('owner_id', 'The selected owner does not exist.');
            }
            if ((string) $requestedOwnerId !== (string) $currentOwnerId
                && $this->authorization->denies($user, 'pages.assign_owner', $page)
            ) {
                return Response::json(['message' => 'Forbidden'], 403);
            }
            $currentOwnerId = $requestedOwnerId;
        }

        $publicationChanged = $isNew
            ? $isActive || $activeFrom !== null || $activeUntil !== null
            : $isActive !== (bool) $page->is_active
                || $activeFrom !== $this->databaseDate($page->active_from)
                || $activeUntil !== $this->databaseDate($page->active_until);

        $authorizationPage = $page;
        if ($isNew) {
            $authorizationPage->owner_id = $currentOwnerId;
        }
        $classificationChanged = ($publication['kind'] ?? null) !== ($previousPublication['kind'] ?? null)
            || ($publication['category_ids'] ?? []) !== ($previousPublication['category_ids'] ?? []);
        if (!$draftOnly && ($publicationChanged || ($isActive && ($attached !== [] || $addingCover || $classificationChanged)))
            && $this->authorization->denies($user, 'pages.publish', $authorizationPage)
        ) {
            return Response::json(['message' => 'Publishing this page is forbidden.'], 403);
        }
        if (($attached !== [] || $addingCover) && $this->authorization->denies($user, 'media.view')) {
            return Response::json(['message' => 'Adding media to this page is forbidden.', 'code' => 'media_reference_forbidden'], 403);
        }
        if (($publicationRequested || $draftOnly) && $publication !== null) {
            try {
                $this->publications->validateReferences($publication);
            } catch (PublicationValidation $error) {
                return $this->invalid($error->field, $error->getMessage());
            }
        }
        $mediaToVerify = $restoring ? $currentMedia : $attached;
        if ($mediaToVerify !== []) {
            try {
                app(MediaLibrary::class)->verifyReferences($mediaToVerify);
            } catch (ComponentFailure $error) {
                if ($restoring && $error->getMessage() === 'media_missing_reference') {
                    return $this->invalid('content_document', 'This revision references a file that is no longer in the media library.');
                }

                return $this->componentError($error);
            }
        }

        $attributes = [
            'slug' => $validated['slug'],
            'title' => $validated['title'],
            'sort_order' => (int) ($validated['sort_order'] ?? 1),
            'meta_title' => $validated['meta_title'] !== '' ? $validated['meta_title'] : null,
            'meta_description' => $validated['meta_description'] !== '' ? $validated['meta_description'] : null,
            'content' => $projection ?? $validated['content'],
            'is_active' => (int) $isActive,
            'active_from' => $activeFrom,
            'active_until' => $activeUntil,
            'owner_id' => $currentOwnerId,
            'updated_by' => $user->id,
        ];

        if ($document !== null) {
            $attributes['content_document'] = ComponentDocument::encode($document);
        }
        if ($scheduled && !$this->availableAt($attributes, $this->nowUtc())) {
            return $this->invalid('publish_at', 'The publication window of the draft has ended.');
        }
        $before = $isNew ? null : clone $page;
        if ($draftOnly) {
            if (!$this->drafts->save($page, $attributes, $publication === null ? null : array_diff_key($publication, ['categories' => true]), $currentMedia)) {
                return WriteRevision::conflict();
            }

            if ($before !== null) {
                $this->history->captureBaseline($before, $previousPublication, $previousDraft, $this->historyState($before));
            }
            $this->history->append($page, $attributes, $publication, 'draft', $this->clock->now());

            return $this->draftResponse($page, $calendar, $restoring ? 'Page revision restored as a draft.' : 'Page draft saved successfully.');
        }
        if ($isNew) {
            $attributes['created_by'] = $user->id;
        }

        if (!$isActive && !$restoring) {
            $attributes['activated_at'] = null;
        } elseif ($isActive && $page->activated_at === null) {
            $attributes['activated_at'] = DateTime::now($this->clock, 'UTC')->format(DateTime::DATABASE_FORMAT);
        }

        if ($revision === null || $isNew) {
            $page->fill($attributes);
            $page->save();
            $page->revision = 1;
        } else {
            $attributes['revision'] = $revision + 1;
            $updatedAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $attributes['updated_at'] = $updatedAt->format(DateTime::DATABASE_FORMAT);
            if (db()->table('pages')->where('id', $page->id)->where('revision', $revision)->update($attributes) !== 1) {
                return WriteRevision::conflict();
            }
            $page->fill($attributes);
            $page->revision = $attributes['revision'];
            $page->setAttribute('updated_at', $attributes['updated_at']);
        }
        if ($attached !== [] || $detached !== []) {
            app(MediaLibrary::class)->syncReferences($page->id, $attached, $detached);
        }
        $savedPublication = $previousPublication;
        if ($publicationRequested) {
            $pageId = $page->id ?? throw new RuntimeException('Unable to store publication without a page identifier.');
            $this->publications->replace($pageId, $previousPublication, $publication);
            $savedPublication = $this->publications->find($pageId);
        }

        if ($promoting) {
            $this->drafts->discard($page);
        }
        if ($before !== null) {
            $this->history->captureBaseline($before, $previousPublication, $previousDraft, $this->historyState($before));
        }
        $this->history->append($page, $attributes, $savedPublication, $this->historyState($page), $page->updated_at ?? $page->created_at);

        return Response::json([
            'message' => match (true) {
                $promoting => 'Page draft published successfully.',
                $restoring => 'Page revision restored successfully.',
                default => 'Page saved successfully.',
            },
            'page' => $this->payload($page, $savedPublication, $calendar) + ($document === null ? [] : ['content_document' => $document]),
            'draft' => null,
            'calendar' => $calendar->payload(),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @param Publication|null $publication
     * @return array<string,mixed>
     */
    private function editorPage(Page $page, SiteCalendar $calendar, ?array $publication): array
    {
        $payload = $this->payload($page, $publication, $calendar);
        if ($page->content_document === null) {
            return $payload;
        }
        try {
            $registry = ComponentRegistry::active(app(ModuleManager::class));

            return $payload + ['content_document' => ComponentDocument::persisted($page->content_document, $page->content, $registry)];
        } catch (ComponentFailure $error) {
            $reference = $this->componentReference($error);
            unset($payload['content']);

            return $payload + ['component_error' => ['code' => 'content_unavailable', 'reference' => $reference]];
        }
    }

    private function componentError(ComponentFailure $error, ?SiteCalendar $calendar = null): Response
    {
        $details = $calendar === null ? [] : ['calendar' => $calendar->payload()];
        if ($error->status === 422) {
            return Response::json(['message' => 'The document is invalid.', 'code' => $error->getMessage(),
                'errors' => [$error->field => ['Check this component value.']]] + $details, 422);
        }
        $reference = $this->componentReference($error);

        return Response::json(['message' => 'Structured content is unavailable.', 'code' => 'content_unavailable',
            'reference' => $reference] + $details, $error->status, ['Cache-Control' => 'private, no-store', 'X-Annabel-Reference' => $reference]);
    }

    private function componentReference(ComponentFailure $error): string
    {
        $reference = bin2hex(random_bytes(8));
        FailureDiagnostics::record('Annabel Page authoring', $reference, $error->status, $error);

        return $reference;
    }

    /**
     * @param Publication|null $publication
     * @return array<string, mixed>
     */
    private function payload(Page $page, ?array $publication, SiteCalendar $calendar): array
    {
        $from = $page->active_from;
        $until = $page->active_until;
        $created = $page->created_at;
        $activated = $page->activated_at;
        $updated = $page->updated_at;
        $published = $from !== null && ($activated === null || $from > $activated) ? $from : ($activated ?? $created);
        $display = static fn (?\DateTimeInterface $instant): ?string => $instant === null
            ? null : $calendar->format(DateTime::fromInterface($instant));

        return [
            'id' => $page->id,
            'revision' => $page->revision,
            'created_by' => $page->created_by,
            'owner_id' => $page->owner_id,
            'updated_by' => $page->updated_by,
            'slug' => (string) $page->slug,
            'title' => (string) $page->title,
            'sort_order' => (int) $page->sort_order,
            'meta_title' => (string) ($page->meta_title ?? ''),
            'meta_description' => (string) ($page->meta_description ?? ''),
            'publication' => $publication,
            'content' => (string) $page->content,
            'content_mode' => $page->content_document === null ? 'plain-text' : 'components-v1',
            'is_active' => (bool) $page->is_active,
            'has_live_version' => $this->hasLiveVersion($page),
            'created_at' => $created?->format(DATE_ATOM),
            'activated_at' => $activated?->format(DATE_ATOM),
            'updated_at' => $updated?->format(DATE_ATOM),
            'active_from' => $this->toIso8601($from),
            'active_until' => $this->toIso8601($until),
            'schedule_wall' => [
                'active_from' => $calendar->wallMinute($from),
                'active_until' => $calendar->wallMinute($until),
            ],
            'display_times' => [
                'created_at' => $display($created),
                'updated_at' => $display($updated),
                'publication_date' => $display($published),
            ],
        ];
    }

    private function toUtc(string $value, SiteCalendar $calendar): ?string
    {
        if ($value === '') {
            return null;
        }

        if (SiteCalendar::isLocalMinute($value)) {
            return $calendar->resolveLocalMinute($value)?->format(DateTime::DATABASE_FORMAT);
        }

        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $value) !== 1) {
            return null;
        }

        try {
            $date = DateTime::parse($value);
        } catch (InvalidDateTimeException) {
            return null;
        }

        return $date->toTimezone('UTC')->format(DateTime::DATABASE_FORMAT);
    }

    private function toIso8601(mixed $value): string
    {
        if (!$value instanceof \DateTimeInterface) {
            return '';
        }

        return DateTime::fromInterface($value)
            ->toTimezone('UTC')
            ->format(DATE_ATOM);
    }

    private function databaseDate(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface
            ? DateTime::fromInterface($value)->toTimezone('UTC')->format(DateTime::DATABASE_FORMAT)
            : null;
    }

    /** @return list<array{id: int|string, label: string}> */
    private function ownerOptions(): array
    {
        $users = User::query()->where('is_active', 1);
        $users->getBuilder()->orderBy('username', 'asc');
        $options = [];

        foreach ($users->get() as $user) {
            $options[] = ['id' => $user->id, 'label' => (string) $user->username];
        }

        return $options;
    }

    private function invalid(string $field, string $message): Response
    {
        return Response::json([
            'message' => 'The given data was invalid.',
            'errors' => [$field => [$message]],
        ], 422);
    }

    private function positiveInteger(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return min(1_000_000, max(1, $value));
        }

        if (!is_string($value) || preg_match('/\A\d+\z/', $value) !== 1) {
            return $default;
        }

        return min(1_000_000, max(1, (int) $value));
    }

    /** @return list<string> */
    private function visibleColumns(): array
    {
        $user = $this->users->current();

        if ($user === null) {
            return self::DEFAULT_COLUMNS;
        }

        $preferences = db()->table('admin_table_preferences')
            ->where('user_id', $user->id)
            ->where('table_key', self::TABLE_KEY)
            ->first();

        if (!$preferences || !is_string($preferences['visible_columns'] ?? null)) {
            return self::DEFAULT_COLUMNS;
        }

        $columns = json_decode($preferences['visible_columns'], true);

        if (!is_array($columns)) {
            return self::DEFAULT_COLUMNS;
        }

        $columns = array_values(array_unique(array_filter(
            $columns,
            static fn (mixed $column): bool => is_string($column) && in_array($column, self::ALL_COLUMNS, true),
        )));

        return in_array('actions', $columns, true)
            ? $columns
            : self::DEFAULT_COLUMNS;
    }
}
