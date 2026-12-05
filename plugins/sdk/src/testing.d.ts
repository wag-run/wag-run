import type { Json, Plugin, StepResult, PollResult } from './index';

export interface HarnessOptions {
    /** Credentials by id, as a node's credential input would hold them. */
    credentials?: Record<string, { type: string; config: Record<string, string> }>;
    fetch?: typeof fetch;
}

export interface Harness {
    requests: Array<{ method: string; url: string; headers: Record<string, string>; body?: string }>;
    execute(key: string, args?: { inputs?: Record<string, Json>; state?: Json; resumption?: Json; attempt?: number }): Promise<StepResult>;
    poll(key: string, args?: { inputs?: Record<string, Json>; cursor?: Json }): Promise<PollResult>;
}

export declare function createHarness(plugin: Plugin, options?: HarnessOptions): Harness;
export declare function hostAllowed(patterns: string[], host: string): boolean;
