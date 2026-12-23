<?php

namespace App\Http\Controllers\Inbox;

use App\Enums\AssignmentStatus;
use App\Events\InboxChanged;
use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The inbox: every notification the user has received, newest first. An
 * approval or task opens the request itself and carries a badge saying
 * whether it still needs action, or how it ended: approved, rejected,
 * done (a submitted task), expired or withdrawn. Items the user has opened
 * are greyed out. The list refreshes when an item lands in the inbox or is
 * read on another page.
 */
class InboxController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('inbox/index', [
            'title' => __('inbox.index.title'),
            'items' => Inertia::live(fn (): array => $this->items($user), on: new InboxChanged($user->id)),
            'markAllReadUrl' => route('inbox.mark-all-read'),
        ]);
    }

    /**
     * Mark an item read and go where it points. A link to another host (one
     * the app was served from before, say) loads in full, as a visit can't
     * follow it. A link that isn't a web address, a javascript: URL a
     * workflow stored before links were checked say, opens the dashboard.
     */
    public function open(Request $request, string $notification): SymfonyResponse
    {
        $user = $request->user();
        $item = $user->notifications()->findOrFail($notification);
        $item->markAsRead();
        InboxChanged::for($user);

        $url = $item->data['url'] ?? null;
        $url = is_string($url) && WorkflowNotification::isWebAddress($url) ? $url : route('dashboard');

        if ($request->header('X-Inertia') && ! str_starts_with($url, $request->getSchemeAndHttpHost().'/')) {
            return Inertia::location($url);
        }

        return redirect($url);
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);
        InboxChanged::for($request->user());

        return back();
    }

    /**
     * A page of the inbox, each item with the badge of the approval or task
     * it points to.
     *
     * @return array{data: list<array<string, mixed>>, current_page: int, last_page: int, total: int, from: int|null, to: int|null}
     */
    protected function items(User $user): array
    {
        $page = $user->notifications()->paginate(25);
        $ids = collect($page->items())->pluck('data.assignment_id')->filter()->unique()->values();
        $assignments = $ids->isEmpty() ? collect() : Assignment::query()->whereIn('id', $ids)->get()->keyBy('id');

        return [
            'data' => array_values(collect($page->items())->map(fn (DatabaseNotification $item): array => [
                'id' => $item->id,
                'icon' => $item->data['icon'] ?? 'bell',
                'title' => $item->data['title'] ?? '',
                'body' => $item->data['body'] ?? '',
                'read' => $item->read_at !== null,
                'created' => $item->created_at->diffForHumans(),
                'badge' => $this->badge($assignments->get($item->data['assignment_id'] ?? '')),
                'openUrl' => route('inbox.open', $item->id),
            ])->all()),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ];
    }

    /**
     * @return array{test: string, label: string, color: string}|null
     */
    protected function badge(?Assignment $assignment): ?array
    {
        return match ($assignment?->status) {
            null => null,
            AssignmentStatus::Pending => ['test' => 'action-needed', 'label' => __('inbox.index.action_needed'), 'color' => 'amber'],
            AssignmentStatus::Submitted => ['test' => 'done', 'label' => __('common.done'), 'color' => 'green'],
            default => ['test' => 'outcome', 'label' => $assignment->status->label(), 'color' => $assignment->status->color()],
        };
    }
}
