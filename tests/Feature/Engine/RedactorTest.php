<?php

namespace Tests\Feature\Engine;

use App\Engine\Masking\MaskPath;
use App\Engine\Masking\MaskRules;
use App\Engine\Redactor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RedactorTest extends TestCase
{
    private const M = Redactor::MASK;

    public function test_values_under_secret_names_are_masked_at_any_depth_ignoring_case_dashes_and_underscores(): void
    {
        [$masked, $values] = (new Redactor)->split([
            'headers' => ['authorization' => 'Bearer abc', 'Set-Cookie' => ['a=1', 'b=2'], 'Content-Type' => 'application/json'],
            'body' => ['data' => ['user' => ['apiKey' => 'k-1', 'API_KEY' => 'k-2', 'refresh_token' => 'r-1', 'name' => 'Ada']], 'Password' => 'hunter2'],
            'list' => [['name' => 'X-Api-Key', 'value' => 'from-a-row']],
        ]);

        $this->assertSame([
            'headers' => ['authorization' => self::M, 'Set-Cookie' => [self::M, self::M], 'Content-Type' => 'application/json'],
            'body' => ['data' => ['user' => ['apiKey' => self::M, 'API_KEY' => self::M, 'refresh_token' => self::M, 'name' => 'Ada']], 'Password' => self::M],
            'list' => [['name' => 'X-Api-Key', 'value' => self::M]],
        ], $masked);
        $this->assertContains(['path' => ['body', 'data', 'user', 'refresh_token'], 'value' => 'r-1'], $values);
        $this->assertContains(['path' => ['headers', 'Set-Cookie', 1], 'value' => 'b=2'], $values);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function secretLookingValues(): array
    {
        return [
            'a JWT' => ['token eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJl expired', 'token '.self::M.' expired'],
            'a bearer token' => ['Bearer abcdefgh12345678', 'Bearer '.self::M],
            'basic credentials' => ['Basic '.base64_encode('ada:hunter2'), 'Basic '.self::M],
            'a GitHub token' => ['use ghp_aBcDeFgHiJkLmNoPqRsTuVwXyZ012345', 'use '.self::M],
            'an sk- key' => ['sk-proj-abcdefghijklmnop1234', self::M],
            'a Slack token' => ['xoxb-1234567890-abcdefghij', self::M],
            'an AWS key id' => ['AKIAIOSFODNN7EXAMPLE', self::M],
            'a GitLab token' => ['glpat'.'-'.str_repeat('x1Y2', 5), self::M],
            'a Stripe secret key' => ['key=sk'.'_live_'.str_repeat('a1B2', 6), 'key='.self::M],
            'a Stripe restricted key' => ['rk'.'_live_'.str_repeat('a1B2', 6), self::M],
            'a Stripe test key' => ['sk'.'_test_'.str_repeat('a1B2', 6), self::M],
            'a Stripe webhook secret' => ['whsec'.'_'.str_repeat('a1B2', 8), self::M],
            'a Slack user token' => ['xoxp'.'-1234567890-abcdefghij', self::M],
            'a Slack app token' => ['xapp'.'-1-A0123456789-abcdef', self::M],
            'a Slack webhook URL' => ['https://hooks.slack.com/services/'.'T0000/B0000/'.str_repeat('x', 24), 'https://hooks.slack.com/services/'.self::M],
            'a Discord webhook URL' => ['https://discord.com/api/webhooks/'.'123456789/'.str_repeat('x_Y-', 8), 'https://discord.com/api/webhooks/'.self::M],
            'a temporary AWS key id' => ['ASIA'.'IOSFODNN7EXAMPLE', self::M],
            'an Azure account key' => ['DefaultEndpointsProtocol=https;AccountName=ada;AccountKey='.str_repeat('aB1+', 8).'==;', 'DefaultEndpointsProtocol=https;AccountName=ada;AccountKey='.self::M.';'],
            'a Google API key' => ['AIza'.str_repeat('x1Y2-', 7), self::M],
            'a Google access token' => ['ya29'.'.'.str_repeat('x1Y2', 8), self::M],
            'a Google client secret' => ['GOCSPX'.'-'.str_repeat('x1Y2', 7), self::M],
            'a SendGrid key' => ['SG'.'.'.str_repeat('x1Y2', 5).'.'.str_repeat('x1Y2', 10), self::M],
            'an npm token' => ['npm'.'_'.str_repeat('x1Y2', 9), self::M],
            'a PyPI token' => ['pypi'.'-AgEIcHlwaS5vcmc'.str_repeat('x1Y2', 15), self::M],
            'a Hugging Face token' => ['hf'.'_'.str_repeat('x1Y2', 9), self::M],
            'a Shopify token' => ['shpat'.'_'.str_repeat('a1b2', 8), self::M],
            'a DigitalOcean token' => ['dop'.'_v1_'.str_repeat('a1b2', 16), self::M],
            'a PEM private key' => ["key:\n-----BEGIN RSA PRIVATE KEY-----\nMIIEow".str_repeat('AIza', 12)."\n-----END RSA PRIVATE KEY-----\ndone", "key:\n".self::M."\ndone"],
            'a cut-off PEM private key' => ["-----BEGIN PRIVATE KEY-----\nMIIEvQ", self::M],
            'credentials in a URL' => ['https://ada:hunter2@db.example.com/x', 'https://ada:'.self::M.'@db.example.com/x'],
            'an access token in a query' => ['https://api.example.com/x?access_token=abc123&page=2', 'https://api.example.com/x?access_token='.self::M.'&page=2'],
            'an AWS signature' => ['https://s3.example.com/f?X-Amz-Signature=deadbeef&X-Amz-Expires=60', 'https://s3.example.com/f?X-Amz-Signature='.self::M.'&X-Amz-Expires=60'],
            'a secret-named query parameter' => ['https://api.example.com/x?api_key=abc123', 'https://api.example.com/x?api_key='.self::M],
        ];
    }

    #[DataProvider('secretLookingValues')]
    public function test_values_that_look_like_secrets_are_masked_wherever_they_are(string $value, string $expected): void
    {
        [$masked, $values] = (new Redactor)->split(['note' => $value]);

        $this->assertSame(['note' => $expected], $masked);
        $this->assertSame([['path' => ['note'], 'value' => $value]], $values);
    }

    public function test_ordinary_text_is_left_alone(): void
    {
        $text = [
            'note' => 'Basic plan, bearer of good news, sk-1, https://example.com/?page=2', 'count' => 12, 'token_count' => 40,
            'lookalikes' => 'sk_live_short, npm_config_cache, SG.1, hf_hub, AIza, ya29.1, https://hooks.slack.com/services/',
            'public_key' => "-----BEGIN PUBLIC KEY-----\nMIIBIjAN\n-----END PUBLIC KEY-----",
            'certificate' => "-----BEGIN CERTIFICATE-----\nMIIDdzCC\n-----END CERTIFICATE-----",
        ];

        $this->assertSame($text, (new Redactor)->mask($text));
    }

    public function test_a_value_masked_by_name_is_masked_wherever_else_it_appears(): void
    {
        $masked = (new Redactor)->mask(['token' => 'opaque-1234', 'url' => 'https://x.test/?t=opaque-1234', 'log' => 'sent opaque-1234']);

        $this->assertSame(['token' => self::M, 'url' => 'https://x.test/?t='.self::M, 'log' => 'sent '.self::M], $masked);
    }

    public function test_the_organizations_names_are_masked_with_a_star_for_any_start_or_end(): void
    {
        $redactor = new Redactor([], ['X-Vault-Token', '*_license', 'tenant*']);

        $this->assertSame(
            ['x_vault_token' => self::M, 'pro_license' => self::M, 'TenantKey' => self::M, 'license' => 'free'],
            $redactor->mask(['x_vault_token' => 'v-1', 'pro_license' => 'l-1', 'TenantKey' => 't-1', 'license' => 'free']),
        );
        $this->assertSame(['organization', '*_license'], $redactor->nameMatch('ProLicense'));
    }

    public function test_always_mask_paths_mask_a_place_and_everything_in_it(): void
    {
        $rules = new MaskRules([MaskPath::parse('data[*].license'), MaskPath::parse('meta')]);

        $this->assertSame(
            ['data' => [['license' => self::M, 'id' => 1], ['license' => self::M, 'id' => 2]], 'meta' => ['a' => self::M, 'b' => [self::M]]],
            (new Redactor)->mask(['data' => [['license' => 'L-1', 'id' => 1], ['license' => 'L-2', 'id' => 2]], 'meta' => ['a' => 'x', 'b' => [7]]], $rules),
        );
    }

    public function test_never_mask_turns_off_a_name_match_at_one_path_but_not_a_known_secret(): void
    {
        $rules = new MaskRules(never: [MaskPath::parse('body.next_page_token'), MaskPath::parse('body.items[*].token'), MaskPath::parse('body.copy_token')]);
        $redactor = new Redactor(['known-secret-value']);

        $masked = $redactor->mask(['body' => [
            'next_page_token' => 'page-2',
            'other_token' => 'still-masked',
            'items' => [['token' => 'item-1'], ['token' => 'item-2']],
            'copy_token' => 'known-secret-value',
        ]], $rules);

        $this->assertSame([
            'next_page_token' => 'page-2',
            'other_token' => self::M,
            'items' => [['token' => 'item-1'], ['token' => 'item-2']],
            'copy_token' => self::M,
        ], $masked['body']);
    }

    public function test_never_mask_lets_a_value_that_looks_like_a_secret_through_at_its_path_only_unless_the_run_masks_it_elsewhere(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJl';
        $other = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ1c2VyIn0.b3RoZXJzaWc';
        $rules = new MaskRules(never: [MaskPath::parse('body.session_token'), MaskPath::parse('body.notes[*]'), MaskPath::parse('body.copy'), MaskPath::parse('body.nested')]);

        [$masked, $found] = (new Redactor)->split(['body' => [
            'session_token' => $jwt,
            'notes' => ['Bearer zyxwvutsrqpo', 'sk-zyxwvutsrqponmlkjih'],
            'copy' => 'token: '.$other,
            'nested' => ['inner' => 'Bearer abcdefghijkl'],
            'elsewhere' => $other,
        ]], $rules);

        $this->assertSame([
            'session_token' => $jwt,
            'notes' => ['Bearer zyxwvutsrqpo', 'sk-zyxwvutsrqponmlkjih'],
            'copy' => 'token: '.self::M,
            'nested' => ['inner' => 'Bearer '.self::M],
            'elsewhere' => self::M,
        ], $masked['body']);
        $this->assertEqualsCanonicalizing([['body', 'copy'], ['body', 'nested', 'inner'], ['body', 'elsewhere']], array_column($found, 'path'));
    }

    public function test_what_never_mask_lets_through_is_not_masked_again_by_a_name_or_a_shape(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJl';
        $rules = new MaskRules(never: [MaskPath::parse('headers.Authorization'), MaskPath::parse('body'), MaskPath::parse('session')]);
        $redactor = new Redactor;

        $redactor->mask([
            'headers' => ['Authorization' => 'Bearer {{ secrets.api }}'],
            'body' => '{"identity": "me", "secret": "{{ secrets.npm }}"}',
            'session' => 'jwt '.$jwt,
        ], $rules);

        $this->assertEqualsCanonicalizing(['Bearer {{ secrets.api }}', '{{ secrets.npm }}', $jwt], $redactor->letThrough());

        $later = [
            'item' => ['Authorization' => 'Bearer {{ secrets.api }}', 'password' => '{{ secrets.npm }}', 'api_key' => 'never-let-through'],
            'content' => '{"headers": {"Authorization": "Bearer {{ secrets.api }}"}, "secret": "{{ secrets.npm }}"}',
            'url' => 'https://x.test/?access_token='.$jwt,
        ];
        $expected = $later;
        $expected['item']['api_key'] = self::M;

        $this->assertSame($expected, (new Redactor([], [], $redactor->letThrough()))->mask($later));
    }

    public function test_always_mask_and_known_secrets_still_mask_what_was_let_through(): void
    {
        $redactor = new Redactor(['workspace-secret-1'], [], ['Bearer {{ secrets.api }}', 'workspace-secret-1']);

        $masked = $redactor->mask(
            ['token' => 'workspace-secret-1', 'pinned' => 'Bearer {{ secrets.api }}', 'Authorization' => 'Bearer {{ secrets.api }}'],
            new MaskRules([MaskPath::parse('pinned')]),
        );

        $this->assertSame(['token' => self::M, 'pinned' => self::M, 'Authorization' => self::M], $masked);
    }

    public function test_never_mask_does_not_let_through_a_known_secret_or_one_masked_elsewhere_in_the_same_value(): void
    {
        $rules = new MaskRules(never: [MaskPath::parse('a_token'), MaskPath::parse('b_token')]);
        $redactor = new Redactor(['workspace-secret-1']);

        $redactor->mask(['a_token' => 'workspace-secret-1', 'b_token' => 'opaque-5678', 'password' => 'opaque-5678'], $rules);

        $this->assertSame([], $redactor->letThrough());
    }

    public function test_explain_leaves_out_a_name_whose_value_the_run_let_through(): void
    {
        $redactor = new Redactor([], [], ['Bearer {{ secrets.api }}']);

        $reasons = $redactor->explain(
            ['Authorization' => 'Bearer {{ secrets.api }}', 'token' => self::M, 'cookie' => 'Bearer {{ secrets.api }}'],
            new MaskRules(never: [MaskPath::parse('cookie')]),
        );

        $this->assertSame([['token', false], ['cookie', true]], array_map(fn (array $reason) => [MaskPath::format($reason['path']), $reason['never']], $reasons));
    }

    public function test_explain_names_the_secret_name_masked_inside_json_text(): void
    {
        $reasons = (new Redactor)->explain([
            'body' => '{"identity": "me", "secret": "'.self::M.'"}',
            'headers' => '[{"name": "Authorization", "value": "'.self::M.'"}]',
            'note' => '{"text": "Bearer '.self::M.'"}',
        ]);

        $this->assertSame([
            ['body', 'field', 'secret', true],
            ['headers', 'header', 'Authorization', true],
            ['note', 'value', null, false],
        ], array_map(fn (array $reason) => [MaskPath::format($reason['path']), $reason['reason'], $reason['detail'], $reason['in_json']], $reasons));
    }

    public function test_paths_parse_and_format_keys_with_dots_and_list_positions(): void
    {
        $this->assertSame(['body', 'a.b', 3, null, 'Set-Cookie'], MaskPath::parse('body["a.b"][3][*].Set-Cookie')->segments);
        $this->assertSame('body["a.b"][3].Set-Cookie', MaskPath::format(['body', 'a.b', 3, 'Set-Cookie']));
        $this->assertSame('body.items[*].token', MaskPath::wildcard(['body', 'items', 4, 'token']));

        $this->expectException(\InvalidArgumentException::class);
        MaskPath::parse('body..token');
    }

    public function test_explain_says_why_each_value_of_a_masked_output_was_masked(): void
    {
        $rules = new MaskRules([MaskPath::parse('body.license')], [MaskPath::parse('body.next_page_token'), MaskPath::parse('body.cursor'), MaskPath::parse('body.copy')]);
        $ranWith = new MaskRules(never: [MaskPath::parse('body.copy')]);
        $redactor = new Redactor([], ['X-Tenant-Key']);

        $reasons = $redactor->explain([
            'headers' => ['Set-Cookie' => [self::M], 'X-Tenant-Key' => self::M],
            'body' => ['token' => self::M, 'license' => self::M, 'next_page_token' => 'p2', 'note' => 'Bearer '.self::M, 'cursor' => self::M, 'copy' => self::M],
        ], $rules, $ranWith);

        $this->assertSame([
            ['headers.Set-Cookie', 'header', 'Set-Cookie', false],
            ['headers.X-Tenant-Key', 'organization', 'X-Tenant-Key', false],
            ['body.token', 'field', 'token', false],
            ['body.license', 'always', null, false],
            ['body.next_page_token', 'field', '*_token', true],
            ['body.note', 'value', null, false],
            ['body.cursor', 'value', null, true],
            ['body.copy', 'known', null, false],
        ], array_map(fn (array $reason) => [MaskPath::format($reason['path']), $reason['reason'], $reason['detail'], $reason['never']], $reasons));
    }
}
