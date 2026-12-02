<?php

namespace App\Engine;

use App\Engine\Graph\PlaceholderReferences;
use App\Engine\Templates\TemplateEngine;
use App\Models\Workspace;
use App\Services\DataStore;
use Throwable;

/**
 * The placeholders in a polling trigger's own fields. They are filled in
 * at each check, before any run exists, so they can read only the
 * workspace's data store and secrets.
 */
class TriggerTemplates
{
    /**
     * The names a trigger's own fields can read.
     *
     * @var list<string>
     */
    public const ROOTS = ['store', 'secrets'];

    public function __construct(
        protected TemplateEngine $templates,
        protected PlaceholderReferences $references,
        protected DataStore $store,
    ) {}

    /**
     * Fill in a field's placeholders with the workspace's data store and secrets.
     */
    public function render(string $template, Workspace $workspace): mixed
    {
        if (! str_contains($template, '{{')) {
            return $template;
        }

        return $this->templates->render($template, [
            'store' => new StoreData($workspace, $this->store),
            'secrets' => $workspace->secrets()->get()->pluck('value', 'key')->all(),
        ]);
    }

    /**
     * Whether any of these values has a placeholder that reads something a
     * trigger's fields can't, such as trigger or nodes. A placeholder that
     * can't be parsed is left to fail at the check, as in other fields.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function readsRunData(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_string($value) || ! str_contains($value, '{{')) {
                continue;
            }

            try {
                if (array_diff($this->references->roots($value), self::ROOTS) !== []) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }
}
