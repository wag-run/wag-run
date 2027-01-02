<?php

namespace App\Engine;

use App\Engine\Masking\MaskPath;
use App\Engine\Masking\MaskRules;
use App\Models\Credential;
use App\Models\DelegatedAccessToken;
use App\Models\Execution;
use App\Models\ExecutionMaskedValue;
use App\Models\Organization;
use App\Models\Workspace;

/**
 * Masks secret values before anything is written to a run's rows, so run
 * logs, the run page, the API and MCP never hold them. A value is secret
 * when:
 *
 *  - it sits under a secret-sounding name, at any depth: a header such as
 *    Authorization, a field such as token or client_secret, or a name the
 *    organization added (matched ignoring case, dashes, and underscores),
 *    including inside text that holds JSON, such as a request body;
 *  - it looks like one: a JWT, "Bearer …", a known key prefix, or
 *    credentials in a URL;
 *  - it is one the run already knows: a workspace secret, a credential's
 *    secret values, or anything masked earlier in the same run
 *    (forExecution); or
 *  - the node says so, with an "Always mask" path (MaskRules).
 *
 * A node's "Never mask" paths turn off the names and the shapes, but not
 * the known secrets (MaskRules). What such a path lets through is let
 * through for the rest of the run, wherever it shows up again: a later
 * step's input, a loop's items, another node's output (letThrough). An
 * "Always mask" path and the known secrets still mask it.
 *
 * mask() returns the masked copy only, for what is only ever shown (a
 * step's input, an error). split() also returns the real values it
 * replaced, with their paths, so the engine can keep them while the run is
 * in flight and later steps can still use them (see MaskedValues).
 */
class Redactor
{
    public const MASK = '********';

    /**
     * Values shorter than this are not masked by value, so a secret like
     * "1" does not blank out every digit in a log.
     */
    public const MIN_LENGTH = 4;

    /**
     * Header names whose values are always masked.
     */
    public const SENSITIVE_HEADERS = ['Authorization', 'Proxy-Authorization', 'Cookie', 'Set-Cookie', 'X-Api-Key', 'X-Auth-Token', 'X-CSRF-Token'];

    /**
     * Field names whose values are always masked. A leading * stands for
     * one or more characters, so *_token matches refresh_token.
     */
    public const SENSITIVE_FIELDS = ['token', 'password', 'passwd', 'secret', 'jwt', 'api_key', 'private_key', 'client_secret', 'session_id', '*_token', '*_secret', '*_password'];

    /**
     * What values that look like secrets are recognised by, as shown on the
     * organization's settings.
     */
    public const VALUE_PATTERNS = [
        'JWT', 'Bearer ...', 'Basic ...', '-----BEGIN PRIVATE KEY-----',
        'ghp_...', 'github_pat_...', 'glpat-...', 'sk-...', 'sk_live_...', 'rk_live_...', 'whsec_...',
        'xoxb-...', 'xoxp-...', 'xapp-...', 'hooks.slack.com/services/...', 'discord.com/api/webhooks/...',
        'AKIA...', 'ASIA...', 'AccountKey=...', 'AIza...', 'ya29....', 'GOCSPX-...',
        'SG....', 'npm_...', 'pypi-...', 'hf_...', 'shpat_...', 'dop_v1_...',
        'user:pass@host', '?access_token=', 'X-Amz-Signature',
    ];

    /**
     * Query parameters whose values are masked wherever a URL appears,
     * besides those with a secret-sounding name.
     */
    protected const SENSITIVE_QUERY_PARAMETERS = ['accesstoken', 'xamzsignature', 'xamzcredential', 'xamzsecuritytoken'];

    /**
     * A query parameter: group 1 is kept, group 2 is its name, group 3
     * its value.
     */
    protected const QUERY_PARAMETER = '/([?&]([^=&#\s"\']+)=)([^&#\s"\']+)/';

    /**
     * A Basic authorization header's value: group 1 is kept, group 2 is
     * masked when it decodes to "user:password".
     */
    protected const BASIC = '/(\bBasic\s+)([A-Za-z0-9+\/]{6,}={0,2})/';

    /**
     * Values that look like secrets. Group 1 is kept, group 2 is masked. A
     * PEM private key comes first and is masked whole, so nothing inside
     * its body is matched on its own.
     */
    protected const PATTERNS = [
        '/()(-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----[^"]*?(?:-----END (?:[A-Z0-9]+ )*PRIVATE KEY-----|(?=")|$))/',
        '/()(\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*)/',
        '/(\bBearer\s+)([A-Za-z0-9\-._~+\/]{8,}=*)/',
        '/()(\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}))/',
        '/()(\bgl(?:pat|dt|rt|ptt)-[A-Za-z0-9_-]{20,}(?:\.[A-Za-z0-9_-]+)*)/',
        '/()(\bsk-[A-Za-z0-9_-]{16,})/',
        '/()(\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,})/',
        '/()(\bwhsec_[A-Za-z0-9+\/=]{16,})/',
        '/()(\b(?:xox[abeoprs]|xapp)-[A-Za-z0-9-]{10,})/',
        '/(\bhttps:\/\/hooks\.slack\.com\/(?:services|workflows|triggers)\/)([A-Za-z0-9_\/-]{16,})/',
        '/(\bhttps:\/\/(?:ptb\.|canary\.)?discord(?:app)?\.com\/api\/webhooks\/)(\d+\/[A-Za-z0-9_-]{20,})/',
        '/()(\b(?:AKIA|ASIA)[0-9A-Z]{16}\b)/',
        '/(\b(?:AccountKey|SharedAccessKey)=)([A-Za-z0-9+\/]{20,}={0,2})/',
        '/()(\bAIza[0-9A-Za-z_-]{35})/',
        '/()(\bya29\.[0-9A-Za-z_-]{20,})/',
        '/()(\bGOCSPX-[0-9A-Za-z_-]{20,})/',
        '/()(\bSG\.[A-Za-z0-9_-]{16,}\.[A-Za-z0-9_-]{16,})/',
        '/()(\bnpm_[A-Za-z0-9]{36}\b)/',
        '/()(\bpypi-AgEIcHlwaS5vcmc[A-Za-z0-9_-]{50,})/',
        '/()(\bhf_[A-Za-z0-9]{30,}\b)/',
        '/()(\bshp(?:at|ca|pa|ss)_[a-fA-F0-9]{32}\b)/',
        '/()(\bdo[por]_v1_[a-f0-9]{64}\b)/',
        '/(\b[a-z][a-z0-9+.-]*:\/\/[^\/\s:@"\']+:)([^\/\s@"\']+)(?=@)/i',
    ];

    /**
     * Normalized built-in names, exact or as a suffix, with why each
     * matches, filled on first use.
     *
     * @var array{exact: array<string, array{0: 'header'|'field', 1: string}>, suffix: array<string, array{0: 'field', 1: string}>}|null
     */
    protected static ?array $builtIn = null;

    /**
     * For the last run forExecution() was built for: the secrets found in
     * each of its masked value rows, by row id, with a hash of the row's
     * stored values. A step reads every row of its run, so a long run
     * would otherwise search the same rows again on every step.
     *
     * @var array{execution: string|null, rows: array<int, array{hash: string, secrets: list<string>}>}
     */
    protected static array $rowSecrets = ['execution' => null, 'rows' => []];

    /**
     * The organization's names, normalized, with how each matches.
     *
     * @var list<array{name: string, text: string, prefix: bool, suffix: bool}>
     */
    protected array $names = [];

    /**
     * Values "Never mask" paths have let through, as keys.
     *
     * @var array<string, true>
     */
    protected array $letThrough = [];

    /**
     * What the split() under way would have masked at "Never mask" paths.
     *
     * @var list<string>
     */
    protected array $lettingThrough = [];

    /**
     * @param  list<string>  $values  known secret values, longest first
     * @param  list<string>  $names  the organization's extra names to mask, as entered
     * @param  list<mixed>  $letThrough  values "Never mask" paths have let through
     */
    public function __construct(protected array $values = [], array $names = [], array $letThrough = [])
    {
        foreach ($letThrough as $value) {
            if (is_string($value) && $value !== '') {
                $this->letThrough[$value] = true;
            }
        }

        foreach ($names as $name) {
            $normalized = self::normalize($name);
            $text = trim($normalized, '*');

            if ($text !== '') {
                $this->names[] = ['name' => $name, 'text' => $text, 'prefix' => str_ends_with($normalized, '*'), 'suffix' => str_starts_with($normalized, '*')];
            }
        }
    }

    /**
     * A workspace's secrets and credentials, and the organization's names.
     */
    public static function forWorkspace(Workspace $workspace): self
    {
        return new self(self::known(self::workspaceValues($workspace)), self::organizationNames($workspace));
    }

    /**
     * What forWorkspace() knows, plus every value masked so far in this
     * run, so a token a step received is masked wherever it shows up
     * again: in a URL, a message body, or an error.
     */
    public static function forExecution(Execution $execution): self
    {
        $values = [...self::workspaceValues($execution->workspace), ...self::delegatedValues($execution)];

        foreach (ExecutionMaskedValue::query()->where('execution_id', $execution->id)->get(['id', 'execution_id', 'values']) as $row) {
            array_push($values, ...self::secretsInRow($row));
        }

        return new self(self::known($values), self::organizationNames($execution->workspace), $execution->let_through ?? []);
    }

    /**
     * What forWorkspace() knows, plus what the run let through, for
     * showing a run's data again once it is written: the run page, and
     * the editor's preview and Masking tab.
     */
    public static function forShowing(Workspace $workspace, ?Execution $execution): self
    {
        return new self(self::known(self::workspaceValues($workspace)), self::organizationNames($workspace), $execution->let_through ?? []);
    }

    /**
     * The values "Never mask" paths have let through: the run's own, and
     * those this redactor has found since. They are not masked again by a
     * name or by what they look like.
     *
     * @return list<string>
     */
    public function letThrough(): array
    {
        return array_map(strval(...), array_keys($this->letThrough));
    }

    /**
     * The masked copy of $value. Use it for what is only shown, never read
     * back by a later step.
     */
    public function mask(mixed $value, ?MaskRules $rules = null): mixed
    {
        return $this->split($value, $rules)[0];
    }

    /**
     * The masked copy of $value, and the real values it replaced: each
     * with its path, a list of keys and positions from $value's top, such
     * as ["body", "items", 3, "secret"]. The values found are added to
     * what this redactor knows, so they are masked in what it sees next.
     * What a "Never mask" path let through is added to letThrough() once
     * the whole value is done, so within $value a secret masked in one
     * place is masked in every place, whatever the order of its keys.
     *
     * @return array{0: mixed, 1: list<array{path: list<string|int>, value: mixed}>}
     */
    public function split(mixed $value, ?MaskRules $rules = null): array
    {
        $rules ??= MaskRules::none();
        $found = [];
        $masked = $this->byName($value, [], null, $rules, $found);

        $this->learn(array_map(fn (array $entry) => $entry['value'], $found));

        $masked = $this->byValue($masked, [], $rules, false, $found);

        if ($rules->never !== []) {
            $masked = $this->byValue($masked, [], $rules, true, $found);
        }

        foreach ($this->lettingThrough as $candidate) {
            if ($candidate !== '' && $candidate !== self::MASK && $this->maskKnown($candidate) === $candidate) {
                $this->letThrough[$candidate] = true;
            }
        }

        $this->lettingThrough = [];

        return [$masked, array_map(fn (array $entry) => ['path' => $entry['path'], 'value' => $entry['value']], $found)];
    }

    /**
     * Why each value in $value would be masked, without masking it: for a
     * name, at the key that matched; for an "Always mask" path, at each
     * value; a name whose value the run let through is left out. A value
     * masked by an earlier run (it holds MASK) that the
     * names don't explain is reported by the name masked inside it when it
     * is JSON text (in_json), as looking like a secret, or, when that
     * run's rules ($ranWith) had it in "Never mask", as holding a secret
     * the run knew.
     *
     * @return list<array{path: list<string|int>, reason: string, detail: string|null, never: bool, in_json: bool}>
     */
    public function explain(mixed $value, ?MaskRules $rules = null, ?MaskRules $ranWith = null): array
    {
        $reasons = [];
        $this->explainIn($value, [], null, $rules ?? MaskRules::none(), $ranWith ?? MaskRules::none(), $reasons);

        return array_values($reasons);
    }

    /**
     * Why a key's value is secret by its name, or null when it isn't:
     * ['header', 'Authorization'], ['field', 'token'], or
     * ['organization', 'X-Vault-Token'].
     *
     * @return array{0: 'header'|'field'|'organization', 1: string}|null
     */
    public function nameMatch(string|int $key): ?array
    {
        if (is_int($key)) {
            return null;
        }

        $normalized = self::normalize($key);
        $builtIn = self::builtIn();

        if (isset($builtIn['exact'][$normalized])) {
            return $builtIn['exact'][$normalized];
        }

        foreach ($builtIn['suffix'] as $suffix => $match) {
            if (strlen($normalized) > strlen($suffix) && str_ends_with($normalized, $suffix)) {
                return $match;
            }
        }

        foreach ($this->names as $name) {
            $longer = strlen($normalized) > strlen($name['text']);
            $matches = match (true) {
                $name['prefix'] && $name['suffix'] => $longer && str_contains($normalized, $name['text']),
                $name['prefix'] => $longer && str_starts_with($normalized, $name['text']),
                $name['suffix'] => $longer && str_ends_with($normalized, $name['text']),
                default => $normalized === $name['text'],
            };

            if ($matches) {
                return ['organization', $name['name']];
            }
        }

        return null;
    }

    /**
     * A name as matching compares it: lower case, without dashes and
     * underscores, so "X-Api-Key", "x_api_key" and "xApiKey" are the same.
     */
    public static function normalize(string $name): string
    {
        return strtolower(str_replace(['-', '_', ' '], '', $name));
    }

    /**
     * Whether an organization name is one the settings accept: letters,
     * digits, dashes, underscores and dots, with an optional * at the
     * start or end.
     */
    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^\*?[A-Za-z0-9._-]+\*?$/', $name);
    }

    /**
     * The secrets in every value a masked value row kept, found once for
     * each version of the row.
     *
     * @return list<string>
     */
    protected static function secretsInRow(ExecutionMaskedValue $row): array
    {
        if (self::$rowSecrets['execution'] !== $row->execution_id) {
            self::$rowSecrets = ['execution' => $row->execution_id, 'rows' => []];
        }

        $hash = hash('xxh128', (string) ($row->getAttributes()['values'] ?? ''));
        $found = self::$rowSecrets['rows'][$row->id] ?? null;

        if ($found !== null && $found['hash'] === $hash) {
            return $found['secrets'];
        }

        $secrets = [];

        foreach ($row->realValues() as $entry) {
            array_push($secrets, ...self::secretsIn($entry['value'] ?? null));
        }

        self::$rowSecrets['rows'][$row->id] = ['hash' => $hash, 'secrets' => $secrets];

        return $secrets;
    }

    /**
     * The secrets in a value the engine kept: what in it looks like a
     * secret, or the whole value when nothing does (it was masked by name).
     *
     * @return list<string>
     */
    protected static function secretsIn(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        $secrets = [];

        foreach (self::PATTERNS as $pattern) {
            preg_match_all($pattern, $value, $matches);
            array_push($secrets, ...$matches[2]);
        }

        return $secrets === [] ? [$value] : $secrets;
    }

    /**
     * Mask what sits under a secret name or an "Always mask" path, and note
     * the real values.
     *
     * @param  list<string|int>  $path
     * @param  list<string|int>|null  $matchedAt  where a secret name above this value matched
     * @param  list<array{path: list<string|int>, value: mixed}>  $found
     */
    protected function byName(mixed $value, array $path, ?array $matchedAt, MaskRules $rules, array &$found): mixed
    {
        if (is_array($value)) {
            $pairName = $this->pairName($value);

            foreach ($value as $key => $item) {
                $childPath = [...$path, $key];
                $childMatch = $matchedAt ?? ($this->nameMatch($key) !== null ? $childPath : null);

                if ($childMatch === null && $pairName !== null && $key === 'value') {
                    $childMatch = $childPath;
                }

                $value[$key] = $this->byName($item, $childPath, $childMatch, $rules, $found);
            }

            return $value;
        }

        if ((is_int($value) || is_float($value)) && $rules->alwaysMasks($path)) {
            $found[] = ['path' => $path, 'value' => $value];

            return self::MASK;
        }

        if (! is_string($value) || $value === '' || $value === self::MASK) {
            return $value;
        }

        if ($rules->alwaysMasks($path)) {
            $found[] = ['path' => $path, 'value' => $value];

            return self::MASK;
        }

        if ($matchedAt === null) {
            return $value;
        }

        if ($rules->cancels($matchedAt, $path)) {
            $this->lettingThrough[] = $value;

            return $value;
        }

        if (isset($this->letThrough[$value])) {
            return $value;
        }

        $found[] = ['path' => $path, 'value' => $value];

        return self::MASK;
    }

    /**
     * Mask what looks like a secret or is a known one, in every text value
     * left, and note the real values. Values at a "Never mask" path are
     * skipped, or, with $neverMasked, are the only ones done, for known
     * secrets only, once every other value has been learned from.
     *
     * @param  list<string|int>  $path
     * @param  list<array{path: list<string|int>, value: mixed}>  $found
     */
    protected function byValue(mixed $value, array $path, MaskRules $rules, bool $neverMasked, array &$found): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->byValue($item, [...$path, $key], $rules, $neverMasked, $found);
            }

            return $value;
        }

        if (! is_string($value) || $value === self::MASK || $rules->cancelsValueMatch($path) !== $neverMasked) {
            return $value;
        }

        if ($neverMasked) {
            array_push($this->lettingThrough, ...$this->looksSecretIn($value));
        }

        $masked = $neverMasked ? $this->maskKnown($value) : $this->maskText($value);

        if ($masked !== $value) {
            $found[] = ['path' => $path, 'value' => $value];
        }

        return $masked;
    }

    /**
     * Mask secrets inside a piece of text: known values first, longest
     * first, then anything that looks like a secret.
     */
    protected function maskText(string $text): string
    {
        $this->learnFromJson($text);
        $text = $this->maskKnown($text);

        foreach (self::PATTERNS as $pattern) {
            $text = (string) preg_replace_callback($pattern, function (array $match): string {
                if (isset($this->letThrough[$match[2]])) {
                    return $match[0];
                }

                $this->learn([$match[2]]);

                return $match[1].self::MASK;
            }, $text);
        }

        $text = (string) preg_replace_callback(self::BASIC, fn (array $match): string => $this->isBasicCredentials($match[2]) && ! isset($this->letThrough[$match[2]])
            ? $match[1].self::MASK
            : $match[0], $text);

        return (string) preg_replace_callback(self::QUERY_PARAMETER, fn (array $match): string => $this->isSecretParameter($match[2]) && ! isset($this->letThrough[$match[3]])
            ? $match[1].self::MASK
            : $match[0], $text);
    }

    /**
     * What maskText() would mask in a piece of text for its name or its
     * shape: values under secret names in JSON text, and what looks like
     * a secret.
     *
     * @return list<string>
     */
    protected function looksSecretIn(string $text): array
    {
        $secrets = array_filter(array_map(fn (array $entry) => $entry['value'], $this->underNamesInJson($text)), is_string(...));

        foreach (self::PATTERNS as $pattern) {
            preg_match_all($pattern, $text, $matches);
            array_push($secrets, ...$matches[2]);
        }

        preg_match_all(self::BASIC, $text, $matches);
        array_push($secrets, ...array_filter($matches[2], $this->isBasicCredentials(...)));

        preg_match_all(self::QUERY_PARAMETER, $text, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if ($this->isSecretParameter($match[2])) {
                $secrets[] = $match[3];
            }
        }

        return array_values($secrets);
    }

    protected function isBasicCredentials(string $encoded): bool
    {
        $decoded = base64_decode($encoded, true);

        return $decoded !== false && str_contains($decoded, ':');
    }

    protected function isSecretParameter(string $encodedName): bool
    {
        $name = rawurldecode($encodedName);

        return in_array(self::normalize($name), self::SENSITIVE_QUERY_PARAMETERS, true) || $this->nameMatch($name) !== null;
    }

    /**
     * Mask the secrets this redactor knows inside a piece of text, longest
     * first.
     */
    protected function maskKnown(string $text): string
    {
        return $this->values === [] ? $text : str_replace($this->values, self::MASK, $text);
    }

    /**
     * Text that holds JSON, such as a request body as a step was given
     * it, is read for values under secret names, which are then masked
     * inside the text.
     */
    protected function learnFromJson(string $text): void
    {
        $this->learn(array_map(fn (array $entry) => $entry['value'], $this->underNamesInJson($text)));
    }

    /**
     * The values under secret names in text that holds JSON, but for
     * those already let through.
     *
     * @return list<array{path: list<string|int>, value: mixed}>
     */
    protected function underNamesInJson(string $text): array
    {
        $trimmed = ltrim($text);

        if ($trimmed === '' || ! in_array($trimmed[0], ['{', '['], true)) {
            return [];
        }

        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            return [];
        }

        $found = [];
        $this->byName($decoded, [], null, MaskRules::none(), $found);

        return $found;
    }

    /**
     * @param  list<string|int>  $path
     * @param  list<string|int>|null  $matchedAt
     * @param  array<string, array{path: list<string|int>, reason: string, detail: string|null, never: bool, in_json: bool}>  $reasons
     */
    protected function explainIn(mixed $value, array $path, ?array $matchedAt, MaskRules $rules, MaskRules $ranWith, array &$reasons): void
    {
        if (is_array($value)) {
            $pairName = $this->pairName($value);

            foreach ($value as $key => $item) {
                $childPath = [...$path, $key];
                $match = $matchedAt === null ? $this->nameMatch($key) : null;

                if ($match === null && $matchedAt === null && $pairName !== null && $key === 'value') {
                    $match = $pairName;
                }

                $never = $match !== null && $rules->cancels($childPath, $childPath);

                if ($match !== null && $this->holdsText($item, letThrough: $never)) {
                    $reasons[MaskPath::format($childPath)] = [
                        'path' => $childPath,
                        'reason' => $match[0],
                        'detail' => $match[1],
                        'never' => $never,
                        'in_json' => false,
                    ];
                }

                $this->explainIn($item, $childPath, $matchedAt ?? ($match !== null ? $childPath : null), $rules, $ranWith, $reasons);
            }

            return;
        }

        if (! is_string($value) || $value === '' || $matchedAt !== null) {
            return;
        }

        $key = MaskPath::format($path);

        if ($rules->alwaysMasks($path)) {
            $reasons[$key] = ['path' => $path, 'reason' => 'always', 'detail' => null, 'never' => false, 'in_json' => false];
        } elseif (str_contains($value, self::MASK)) {
            $known = $ranWith->cancelsValueMatch($path);
            $inJson = $known ? null : $this->nameInJson($value);
            $reasons[$key] = [
                'path' => $path,
                'reason' => $known ? 'known' : ($inJson[0] ?? 'value'),
                'detail' => $inJson[1] ?? null,
                'never' => ! $known && $rules->cancelsValueMatch($path),
                'in_json' => $inJson !== null,
            ];
        }
    }

    /**
     * For a {name, value} or {key, value} row, as a list of headers can be
     * written, why the name is secret.
     *
     * @param  array<array-key, mixed>  $row
     * @return array{0: 'header'|'field'|'organization', 1: string}|null
     */
    protected function pairName(array $row): ?array
    {
        if (! array_key_exists('value', $row) || count($row) > 3) {
            return null;
        }

        $name = $row['name'] ?? $row['key'] ?? null;

        return is_string($name) ? $this->nameMatch($name) : null;
    }

    /**
     * For JSON text, the first secret name it holds a masked value under,
     * as nameMatch() gives it.
     *
     * @return array{0: 'header'|'field'|'organization', 1: string}|null
     */
    protected function nameInJson(string $text): ?array
    {
        $trimmed = ltrim($text);
        $decoded = $trimmed !== '' && in_array($trimmed[0], ['{', '['], true) ? json_decode($text, true) : null;

        if (! is_array($decoded)) {
            return null;
        }

        $reasons = [];
        $this->explainIn($decoded, [], null, MaskRules::none(), MaskRules::none(), $reasons);

        foreach ($reasons as $reason) {
            if (in_array($reason['reason'], ['header', 'field', 'organization'], true) && $reason['detail'] !== null) {
                return [$reason['reason'], $reason['detail']];
            }
        }

        return null;
    }

    /**
     * Whether a value under a secret name holds text its name masks:
     * any text, or with $letThrough false, any the run didn't let through.
     */
    protected function holdsText(mixed $value, bool $letThrough): bool
    {
        if (is_array($value)) {
            return array_any($value, fn (mixed $item) => $this->holdsText($item, $letThrough));
        }

        return is_string($value) && $value !== '' && ($letThrough || ! isset($this->letThrough[$value]));
    }

    /**
     * Add values to the ones this redactor masks wherever they appear.
     *
     * @param  list<mixed>  $values
     */
    protected function learn(array $values): void
    {
        $values = self::known([...$this->values, ...$values]);

        if ($values !== $this->values) {
            $this->values = $values;
        }
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string> those long enough to mask, longest first
     */
    protected static function known(array $values): array
    {
        $values = array_values(array_unique(array_filter(
            array_map(fn (mixed $value) => is_scalar($value) ? (string) $value : '', $values),
            fn (string $value) => mb_strlen($value) >= self::MIN_LENGTH && $value !== self::MASK,
        )));

        usort($values, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return $values;
    }

    /**
     * @return list<mixed>
     */
    protected static function workspaceValues(Workspace $workspace): array
    {
        $values = $workspace->secrets()->get()->pluck('value')->all();

        foreach ($workspace->credentials()->get() as $credential) {
            /** @var Credential $credential */
            array_push($values, ...$credential->secretValues());
        }

        return array_values($values);
    }

    /**
     * The tokens issued for the person the run acts as, through delegated
     * access.
     *
     * @return list<string>
     */
    protected static function delegatedValues(Execution $execution): array
    {
        if ($execution->acts_as === null) {
            return [];
        }

        $tokens = DelegatedAccessToken::query()->where('user_id', $execution->acts_as)->get()
            ->map(fn (DelegatedAccessToken $token) => $token->access_token)
            ->all();

        return array_values(array_filter($tokens, fn (string $token) => $token !== ''));
    }

    /**
     * @return list<string>
     */
    protected static function organizationNames(Workspace $workspace): array
    {
        return array_values(array_filter($workspace->organization->sensitive_keys ?? [], 'is_string'));
    }

    /**
     * @return array{exact: array<string, array{0: 'header'|'field', 1: string}>, suffix: array<string, array{0: 'field', 1: string}>}
     */
    protected static function builtIn(): array
    {
        if (self::$builtIn !== null) {
            return self::$builtIn;
        }

        $exact = [];
        $suffix = [];

        foreach (self::SENSITIVE_HEADERS as $header) {
            $exact[self::normalize($header)] = ['header', $header];
        }

        foreach (self::SENSITIVE_FIELDS as $field) {
            if (str_starts_with($field, '*')) {
                $suffix[self::normalize(ltrim($field, '*'))] = ['field', $field];
            } else {
                $exact[self::normalize($field)] ??= ['field', $field];
            }
        }

        return self::$builtIn = ['exact' => $exact, 'suffix' => $suffix];
    }
}
