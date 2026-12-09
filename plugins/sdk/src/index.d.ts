/** Any value that survives JSON. Large integers are strings, dates ISO strings. */
export type Json = null | boolean | number | string | Json[] | { [key: string]: Json };

export declare const SDK_VERSION: '1';

export type FieldType =
    | 'text' | 'textarea' | 'number' | 'boolean' | 'select' | 'json' | 'list' | 'key_value'
    | 'credential' | 'duration' | 'cron' | 'timezone';

export interface Field {
    name: string;
    label: string;
    type: FieldType;
    required: boolean;
    default: Json;
    description: string | null;
    templated: boolean;
    options: Record<string, string>;
    credential_types: string[];
    fields: Field[];
    visible_when: Record<string, string | string[]>;
    json_when: Record<string, string | string[]>;
    options_when: Record<string, Record<string, string | string[]>>;
    fold_rows: boolean;
    add_label: string | null;
}

export interface FieldOptions {
    required?: boolean;
    default?: Json;
    description?: string;
    templated?: boolean;
    /** value => label, for select fields */
    options?: Record<string, string>;
    /** Credential types the field accepts: the plugin's own keys, or built-in ones such as "api_token". */
    credentialTypes?: string[];
    fields?: Field[];
    visibleWhen?: Record<string, string | string[]>;
    jsonWhen?: Record<string, string | string[]>;
    optionsWhen?: Record<string, Record<string, string | string[]>>;
    foldRows?: boolean;
    addLabel?: string;
}

type FieldFactory = (name: string, label: string, options?: FieldOptions) => Field;

export declare const field: {
    text: FieldFactory; textarea: FieldFactory; number: FieldFactory; boolean: FieldFactory; select: FieldFactory;
    json: FieldFactory; list: FieldFactory; keyValue: FieldFactory; credential: FieldFactory; duration: FieldFactory;
    cron: FieldFactory; timezone: FieldFactory;
};

export interface Output {
    name: string;
    label: string;
    type: 'string' | 'number' | 'boolean' | 'object' | 'array' | 'file' | 'any';
    description: string | null;
    children: Output[];
}

type OutputFactory = (name: string, label: string, options?: { description?: string; children?: Output[] }) => Output;

export declare const output: {
    string: OutputFactory; number: OutputFactory; boolean: OutputFactory; object: OutputFactory;
    array: OutputFactory; file: OutputFactory; any: OutputFactory;
};

/** Values in templates name the credential's fields: "Bearer {{token}}". */
export type Authentication =
    | { type: 'header'; name: string; value: string }
    | { type: 'query'; name: string; value: string }
    | { type: 'basic'; username: string; password: string }
    | { type: 'scheme'; name: string; settings: Record<string, string> };

export declare const auth: {
    header(name: string, value: string): Authentication;
    bearer(field?: string): Authentication;
    query(name: string, value: string): Authentication;
    basic(username?: string, password?: string): Authentication;
    scheme(name: 'aws_sigv4' | string, settings?: Record<string, string>): Authentication;
};

export interface CredentialField {
    name: string;
    label: string;
    type: 'text' | 'url';
    secret: boolean;
    required: boolean;
    default: string | null;
    help: string | null;
}

export declare const credentialField: {
    text(name: string, label: string, options?: { required?: boolean; default?: string; help?: string }): CredentialField;
    secret(name: string, label: string, options?: { required?: boolean; help?: string }): CredentialField;
    url(name: string, label: string, options?: { required?: boolean; default?: string; help?: string }): CredentialField;
};

export interface CredentialDefinition {
    key: string;
    label: string;
    description?: string;
    fields: CredentialField[];
    authenticate: Authentication;
}

/**
 * A provider people connect their account to with OAuth 2.0. wag runs the
 * flow through an "OAuth app" credential that holds the client ID and
 * secret, keeps the tokens, and refreshes them; the plugin never sees them.
 */
export interface OAuthCredentialDefinition {
    key: string;
    label: string;
    description?: string;
    /** The provider's consent page. https; may use the extra fields as {{name}}. */
    authorizeUrl: string;
    /** The provider's token endpoint. https; may use the extra fields as {{name}}. */
    tokenUrl: string;
    scopes?: string[];
    /** Extra query parameters for the consent page, such as Google's { access_type: 'offline' }. */
    authorizeParameters?: Record<string, string>;
    /** Extra fields people fill in, such as a subdomain the URLs use. */
    fields?: CredentialField[];
    /** How requests are authenticated: a bearer {{access_token}} by default. */
    authenticate?: Authentication;
}

export declare function defineCredential(definition: CredentialDefinition): CredentialDefinition & { kind: 'fields' };
export declare function defineOAuthCredential(definition: OAuthCredentialDefinition): OAuthCredentialDefinition & { kind: 'oauth2' };

export interface HttpRequest {
    method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE' | 'HEAD' | 'OPTIONS';
    url: string;
    query?: Record<string, string | number | boolean>;
    headers?: Record<string, string>;
    /** An object or array is sent as JSON; a string as is. */
    body?: Json;
    /** The id of a credential, as one of the node's credential inputs holds it. The host adds the authentication. */
    credential?: string | null;
    /** Seconds, at most the step's own limit. */
    timeout?: number;
}

export interface HttpResponse {
    status: number;
    ok: boolean;
    /** Lowercase names. */
    headers: Record<string, string>;
    /** Decoded JSON when the response is JSON, otherwise text. */
    body: Json;
}

export type StepResult =
    | { $wag: 'result'; kind: 'complete'; output: Json; port: string }
    | { $wag: 'result'; kind: 'fail'; message: string; retryable: boolean; output: Json }
    | { $wag: 'result'; kind: 'wait'; until: string | null; forResponse: boolean; timeout: string | null; state: Json };

export interface Context<Inputs = Record<string, Json>> {
    /** The node's inputs, placeholders already resolved. */
    readonly inputs: Readonly<Inputs>;
    /** What ctx.wait() saved, when the step runs again after waiting; otherwise null. */
    readonly state: Json;
    /** Why a waiting step runs again: { reason: 'timer' | 'response', payload }. */
    readonly resumption: { reason: 'timer' | 'response'; payload: Json } | null;
    readonly step: { attempt?: number };
    readonly http: { request(request: HttpRequest): Promise<HttpResponse> };
    complete(output?: Json, port?: string): StepResult;
    fail(message: string, options?: { retryable?: boolean; output?: Json }): StepResult;
    /** Stop, and run the step again from scratch later. Never a paused call. */
    wait(options: { until?: string; forResponse?: boolean; timeout?: string; state?: Json }): StepResult;
}

export interface NodeDefinition<Inputs = Record<string, Json>> {
    key: string;
    label: string;
    description?: string;
    /** A Heroicon name. */
    icon?: string;
    /** The palette group, such as "GitHub". */
    category?: string;
    inputs?: Field[];
    outputs?: Output[];
    /** Seconds, at most the host's limit. */
    timeout?: number;
    /** Return a StepResult, or any JSON value to complete with it. */
    execute(ctx: Context<Inputs>): Promise<StepResult | Json> | StepResult | Json;
}

export interface PollResult {
    items: Json[];
    cursor: Json;
}

interface TriggerBase<Inputs> {
    key: string;
    label: string;
    description?: string;
    icon?: string;
    category?: string;
    inputs?: Field[];
    /** The fields of one item. */
    outputs?: Output[];
}

export interface PollingTriggerDefinition<Inputs = Record<string, Json>> extends TriggerBase<Inputs> {
    /** Seconds between checks. */
    pollEvery?: number;
    /** New items since cursor, and the cursor to pass next time. The first call gets null. */
    poll(ctx: Context<Inputs>, cursor: Json): Promise<PollResult> | PollResult;
}

export interface WebhookTriggerDefinition<Inputs = Record<string, Json>> extends TriggerBase<Inputs> {
    /** How the host checks an incoming request's signature before calling receive. */
    signature?: { scheme: 'hmac_sha256'; header: string; prefix?: string } | { scheme: 'none' };
    /** Register ctx.webhook.url with the service. Return what unsubscribe needs. */
    subscribe(ctx: Context<Inputs> & { webhook: { url: string; secret: string } }): Promise<Json> | Json;
    unsubscribe(ctx: Context<Inputs> & { subscription: Json }): Promise<void> | void;
    /** Turn an incoming request into items; [] to ignore it. */
    receive(ctx: Context<Inputs> & { request: { headers: Record<string, string>; body: Json; query: Record<string, string> } }): Promise<Json[]> | Json[];
}

export type TriggerDefinition<Inputs = Record<string, Json>> = PollingTriggerDefinition<Inputs> | WebhookTriggerDefinition<Inputs>;

export interface PluginDefinition {
    label: string;
    description?: string;
    /** Hosts ctx.http may reach: exact names, or "*.example.com" for its subdomains. */
    hosts?: string[];
    /** Built-in credential types the plugin's nodes accept: "api_token", "http_basic", or "oauth2" (an OAuth 2.0 connection's access token). */
    credentialTypes?: string[];
    credentials?: Array<ReturnType<typeof defineCredential> | ReturnType<typeof defineOAuthCredential>>;
    nodes?: NodeDefinition<any>[];
    triggers?: TriggerDefinition<any>[];
}

export interface Plugin {
    $wag: 'plugin';
    sdk: string;
    label: string;
    description: string;
    hosts: string[];
    credentialTypes: string[];
    credentials: Record<string, CredentialDefinition | OAuthCredentialDefinition>;
    nodes: Record<string, NodeDefinition<any>>;
    triggers: Record<string, TriggerDefinition<any>>;
}

export declare function definePlugin(definition: PluginDefinition): Plugin;
export declare function defineNode<Inputs = Record<string, Json>>(definition: NodeDefinition<Inputs>): NodeDefinition<Inputs>;
export declare function defineTrigger<Inputs = Record<string, Json>>(definition: TriggerDefinition<Inputs>): TriggerDefinition<Inputs>;
