<?php

namespace App\Http\Controllers\Admin;

use App\Engine\Redactor;
use App\Models\Organization;
use App\Support\Audit;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Org settings › Masking: the names runs always mask, and the organization's
 * own names added to them.
 */
class MaskingController extends AdminController
{
    public function edit(): Response
    {
        return $this->render('admin/masking', __('admin.masking.title'), [
            'builtIn' => [
                'names' => [...Redactor::SENSITIVE_HEADERS, ...Redactor::SENSITIVE_FIELDS],
                'value_patterns' => array_values(Redactor::VALUE_PATTERNS),
            ],
            'sensitiveKeys' => collect(Organization::current()->sensitive_keys)
                ->values()
                ->map(fn (string $name, int $index): array => ['name' => $name, 'removeUrl' => route('admin.masking.destroy', $index)]),
            'storeUrl' => route('admin.masking.store'),
        ]);
    }

    /**
     * Add a name to the list and save it.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin();

        $sensitiveKeys = Organization::current()->sensitive_keys;
        $request->merge(['newSensitiveKey' => trim((string) $request->input('newSensitiveKey'))]);

        $validated = $request->validate(['newSensitiveKey' => ['required', 'string', 'max:100', function (string $attribute, string $value, Closure $fail) use ($sensitiveKeys) {
            if (! Redactor::isValidName($value)) {
                $fail(__('admin.masking.name_invalid'));
            } elseif (in_array(Redactor::normalize($value), array_map(Redactor::normalize(...), $sensitiveKeys), true)) {
                $fail(__('admin.masking.name_already_listed'));
            } elseif (count($sensitiveKeys) >= 100) {
                $fail(__('admin.masking.too_many_names'));
            }
        }]]);

        return $this->save([...$sensitiveKeys, $validated['newSensitiveKey']], __('admin.masking.name_added', ['name' => $validated['newSensitiveKey']]));
    }

    public function destroy(int $index): RedirectResponse
    {
        $this->authorizeAdmin();

        $sensitiveKeys = Organization::current()->sensitive_keys;
        $name = $sensitiveKeys[$index] ?? null;

        if ($name === null) {
            return back();
        }

        unset($sensitiveKeys[$index]);

        return $this->save(array_values($sensitiveKeys), __('admin.masking.name_removed', ['name' => $name]));
    }

    /**
     * @param  list<string>  $names
     */
    protected function save(array $names, string $toast): RedirectResponse
    {
        $organization = Organization::current();
        $organization->fill(['sensitive_keys' => $names]);

        if ($organization->isDirty()) {
            $changed = $organization->changedFields();
            $organization->save();
            Audit::record('organization.settings_updated', $organization, metadata: ['changed' => $changed]);
        }

        Inertia::flash('toast', ['text' => $toast, 'variant' => 'success']);

        return back();
    }
}
