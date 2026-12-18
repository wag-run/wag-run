<?php

namespace App\Http\Middleware;

use App\Events\InboxChanged;
use App\Models\User;
use App\Support\SidebarNavigation;
use App\Support\WorkspaceSettingsTabs;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the React pages and shares what every page reads: the app's name,
 * the signed-in person, the sidebar, the inbox's unread count (kept live
 * over broadcasting) and the language strings for the React __() helper,
 * so UI text stays in lang/en/*.php. Toasts are Inertia flash data:
 * Inertia::flash('toast', ['text' => …, 'variant' => 'success']).
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * Items a package adds to the account menu, by key, so adding one again
     * on the next boot doesn't repeat it.
     *
     * @var array<string, Closure(User): (array{label: string, url: string, icon: string}|null)>
     */
    private static array $userMenuItems = [];

    /**
     * Adds an item to the account menu, after Org settings. The closure gets
     * the signed-in person and returns the item, or null to leave it out for them.
     *
     * @param  Closure(User): (array{label: string, url: string, icon: string}|null)  $item
     */
    public static function addUserMenuItem(string $key, Closure $item): void
    {
        self::$userMenuItems[$key] = $item;
    }

    /**
     * @var string
     */
    protected $rootView = 'app';

    /**
     * A page that isn't a React page, such as a Blade view, answering a visit
     * from a React page loads in full instead of in Inertia's error dialog.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        if ($request->header('X-Inertia') && $request->isMethod('GET') && ! $response->headers->has('X-Inertia')
            && $response->isSuccessful() && str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return Inertia::location($request->fullUrl());
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'locale' => app()->getLocale(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'initials' => $user->initials(),
                    'isOrgAdmin' => $user->isOrgAdmin(),
                ] : null,
            ],
            // Not "urls": a page's own props replace shared ones of the same name, and many pages pass their own urls.
            'appUrls' => fn (): array => [
                'home' => route('home'),
                'dashboard' => route('dashboard'),
                ...($user ? [
                    'inbox' => route('inbox'),
                    'preferences' => route('profile.edit'),
                    'orgSettings' => route('admin.settings'),
                    'logout' => route('logout'),
                ] : []),
            ],
            'userMenuItems' => fn (): array => $user ? $this->userMenuItems($user) : [],
            'sidebar' => fn (): ?array => $user ? (new SidebarNavigation($request, new WorkspaceSettingsTabs($request)))->toArray($user) : null,
            'inboxUnread' => $user
                ? Inertia::live(fn (): int => $user->unreadNotifications()->count(), on: new InboxChanged($user->id))
                : 0,
        ];
    }

    /**
     * Sent with the first page only: the client keeps them for later visits.
     * A new deploy changes the asset version, which reloads the page and
     * with it the strings.
     *
     * @return array<string, mixed>
     */
    public function shareOnce(Request $request): array
    {
        return [
            ...parent::shareOnce($request),
            'translations' => fn (): array => $this->translations(),
        ];
    }

    /**
     * Every lang file of the current locale, keyed by file name.
     *
     * @return array<string, mixed>
     */
    protected function translations(): array
    {
        return collect(File::files(lang_path(app()->getLocale())))
            ->filter(fn ($file): bool => $file->getExtension() === 'php')
            ->mapWithKeys(fn ($file): array => [$file->getFilenameWithoutExtension() => trans($file->getFilenameWithoutExtension())])
            ->all();
    }

    /**
     * @return list<array{key: string, label: string, url: string, icon: string}>
     */
    protected function userMenuItems(User $user): array
    {
        $items = [];

        foreach (self::$userMenuItems as $key => $item) {
            if ($found = $item($user)) {
                $items[] = ['key' => $key, ...$found];
            }
        }

        return $items;
    }
}
