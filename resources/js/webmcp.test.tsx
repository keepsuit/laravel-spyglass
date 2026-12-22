import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { moduleTools } from './webmcp';

type Registered = { name: string; annotations: { readOnlyHint: boolean }; execute: (input: object, options: { signal: AbortSignal }) => Promise<unknown> };

afterEach(() => {
    cleanup();
    Reflect.deleteProperty(document, 'modelContext');
});

function provide() {
    const registerTool = vi.fn((_tool: Registered, _options: { signal: AbortSignal }) => Promise.resolve());
    Object.defineProperty(document, 'modelContext', { value: { registerTool }, configurable: true });

    return registerTool;
}

function mount(modules: string[]) {
    return render(
        <QueryClientProvider client={new QueryClient()}>
            {modules.map((module) => {
                const Tools = moduleTools[module];
                return <Tools key={module} />;
            })}
        </QueryClientProvider>,
    );
}

const call = { signal: new AbortController().signal };

function respond(body: string) {
    const fetch = vi.fn(async (_url: string, _init?: RequestInit) => new Response(body, { headers: { 'Content-Type': 'application/json' } }));
    globalThis.fetch = fetch as unknown as typeof globalThis.fetch;

    return fetch;
}

describe('WebMCP tools', () => {
    it('registers nothing without WebMCP', () => {
        expect(() => mount(Object.keys(moduleTools))).not.toThrow();
    });

    it('reads the request traces, or one of them by uuid', async () => {
        const registerTool = provide();
        mount(['request-traces']);
        const tools = registerTool.mock.calls.map(([tool]) => tool);
        const [tool] = tools;

        expect(tools.map((tool) => tool.name)).toEqual(['spyglass_request_traces', 'spyglass_add_trace_rule', 'spyglass_update_trace_rule', 'spyglass_delete_trace_rule']);
        expect(tool.annotations.readOnlyHint).toBe(true);

        const fetch = respond('{"items":[]}');
        await tool.execute({ scope: 'acme', limit: 5 }, call);
        await tool.execute({ uuid: 'a/b', scope: 'acme' }, call);
        expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/api/request-traces?format=agent&scope=acme&limit=5', '/api/request-traces/a%2Fb?format=agent']);
    });

    it('reads the failed HTTP calls, or one of them by id, and the health checks', async () => {
        const registerTool = provide();
        mount(['http-calls', 'health']);
        const tools = registerTool.mock.calls.map(([tool]) => tool);

        expect(tools.map((tool) => tool.name)).toEqual(['spyglass_http_calls', 'spyglass_health']);
        expect(tools.every((tool) => tool.annotations.readOnlyHint)).toBe(true);

        const fetch = respond('{"items":[]}');
        await tools[0].execute({ status: '503', host: 'api.stripe.com', limit: 5 }, call);
        await tools[0].execute({ id: 7, status: '503' }, call);
        await tools[1].execute({}, call);
        expect(fetch.mock.calls.map(([url]) => url)).toEqual([
            '/api/http-calls?format=agent&status=503&host=api.stripe.com&limit=5',
            '/api/http-calls/7?format=agent',
            '/api/health?format=agent',
        ]);
    });

    it('reads the sends, or one of them by id', async () => {
        const registerTool = provide();
        mount(['notifications']);
        const [tool, ...others] = registerTool.mock.calls.map(([tool]) => tool);

        expect([tool.name, others]).toEqual(['spyglass_notifications', []]);
        expect(tool.annotations.readOnlyHint).toBe(true);

        const fetch = respond('{"items":[]}');
        await tool.execute({ outcome: 'failed', channel: 'mail', limit: 5 }, call);
        await tool.execute({ id: 7, outcome: 'failed' }, call);
        expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/api/notifications?format=agent&outcome=failed&channel=mail&limit=5', '/api/notifications/7?format=agent']);
    });

    it('registers the tools of the mounted modules only, and unregisters them on unmount', async () => {
        const registerTool = provide();
        const { unmount } = mount(['overview', 'queue', 'logs']);
        const tools = registerTool.mock.calls.map(([tool]) => tool);

        expect(tools.map((tool) => tool.name)).toEqual(['spyglass_status', 'spyglass_failed_jobs', 'spyglass_retry_job', 'spyglass_forget_job', 'spyglass_search_logs']);
        expect(tools.filter((tool) => !tool.annotations.readOnlyHint).map((tool) => tool.name)).toEqual(['spyglass_retry_job', 'spyglass_forget_job']);

        const fetch = respond('{"items":[]}');
        await tools[4].execute({ level: 'error', scope: '' }, call);
        expect(fetch.mock.calls[0][0]).toBe('/api/logs?format=agent&level=error');

        unmount();
        expect(registerTool.mock.calls.every(([, options]) => options.signal.aborted)).toBe(true);
    });

    it.each([
        ['cancel', 0],
        ['confirm', 1],
    ])('posts a write only once the user confirms: %s', async (choice, posts) => {
        const registerTool = provide();
        const fetch = respond('{"outcome":"done","message":null}');
        // Missing in jsdom.
        HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
            this.open = true;
        };
        HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement, value?: string) {
            this.returnValue = value ?? '';
            this.open = false;
            this.dispatchEvent(new Event('close'));
        };

        mount(['queue']);
        const retry = registerTool.mock.calls.map(([tool]) => tool).find((tool) => tool.name === 'spyglass_retry_job')!;
        const result = retry.execute({ uuid: 'a<b>' }, call);

        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        const dialog = document.querySelector('dialog')!;
        expect(dialog.textContent).toContain('Retry failed job a<b>?');
        dialog.close(choice);

        expect(await result).toEqual(posts ? { outcome: 'done', message: null } : { done: false, message: 'The user declined.' });
        expect(fetch).toHaveBeenCalledTimes(posts);
        expect(document.querySelector('dialog')).toBeNull();
    });

    it('reads the alerts, and mutes and unmutes a key once the user confirms', async () => {
        const registerTool = provide();
        mount(['alerts']);
        const tools = registerTool.mock.calls.map(([tool]) => tool);
        const tool = (name: string) => tools.find((tool) => tool.name === name)!;

        expect(tools.map((tool) => tool.name)).toEqual(['spyglass_alerts', 'spyglass_mute_alert', 'spyglass_unmute_alert']);
        expect(tools.filter((tool) => tool.annotations.readOnlyHint).map((tool) => tool.name)).toEqual(['spyglass_alerts']);

        const fetch = respond(
            JSON.stringify({
                open: [{ condition: 'queue.stuck', key_hash: 'abc', key: 'redis:default', subject: 'Queue stuck: redis / default' }],
                recently_alerted: [],
                muted: [{ condition: 'queue.stuck', key_hash: 'a/b', key: 'redis:emails', subject: 'Queue stuck: redis / emails' }],
            }),
        );
        await tool('spyglass_alerts').execute({}, call);

        const muted = tool('spyglass_mute_alert').execute({ condition: 'queue.stuck', key_hash: 'abc', duration: '7d' }, call);
        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        expect(document.querySelector('dialog')!.textContent).toContain('Mute alert queue.stuck: Queue stuck: redis / default for 7d?');
        document.querySelector('dialog')!.close('confirm');
        await muted;

        const unmuted = tool('spyglass_unmute_alert').execute({ condition: 'queue.stuck', key_hash: 'a/b' }, call);
        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        expect(document.querySelector('dialog')!.textContent).toContain('Unmute alert queue.stuck: Queue stuck: redis / emails?');
        document.querySelector('dialog')!.close('confirm');
        await unmuted;

        const unknown = tool('spyglass_unmute_alert').execute({ condition: 'queue.stuck', key_hash: 'zzz' }, call);
        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        expect(document.querySelector('dialog')!.textContent).toContain('Unmute alert queue.stuck: zzz?');
        document.querySelector('dialog')!.close('cancel');
        await unknown;

        expect(fetch.mock.calls.map(([url, init]) => [url, init?.method])).toEqual([
            ['/api/alerts?format=agent', undefined],
            ['/api/alerts?format=agent', undefined],
            ['/api/alerts/queue.stuck/abc/mute/7d', 'POST'],
            ['/api/alerts?format=agent', undefined],
            ['/api/alerts/queue.stuck/a%2Fb/unmute', 'POST'],
            ['/api/alerts?format=agent', undefined],
        ]);
    });

    it('posts a trace rule with its values once the user confirms', async () => {
        const registerTool = provide();
        const fetch = respond('{"id":3}');
        mount(['request-traces']);
        const tool = (name: string) => registerTool.mock.calls.map(([tool]) => tool).find((tool) => tool.name === name)!;

        const added = tool('spyglass_add_trace_rule').execute({ pattern: '/orders/*', scope: 'acme', minutes: 30 }, call);
        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        expect(document.querySelector('dialog')!.textContent).toContain('Trace the requests matching /orders/* of any user in scope acme for 30 minutes, at most 50 request traces?');
        document.querySelector('dialog')!.close('confirm');
        expect(await added).toEqual({ id: 3 });

        const updated = tool('spyglass_update_trace_rule').execute({ id: 3, pattern: '/orders/*', user_id: '7' }, call);
        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        expect(document.querySelector('dialog')!.textContent).toContain('Change trace rule 3 to trace the requests matching /orders/* of user 7 in any scope, keeping its expiry and maximum?');
        document.querySelector('dialog')!.close('confirm');
        await updated;

        expect(fetch.mock.calls.map(([url, init]) => [url, init?.method, String(init?.body)])).toEqual([
            ['/api/request-traces/rules', 'POST', 'pattern=%2Forders%2F*&scope=acme&minutes=30'],
            ['/api/request-traces/rules/3', 'POST', 'pattern=%2Forders%2F*&user_id=7'],
        ]);

        const deleted = tool('spyglass_delete_trace_rule').execute({ id: '3/../../queue' }, call);
        await vi.waitFor(() => expect(document.querySelector('dialog')).not.toBeNull());
        document.querySelector('dialog')!.close('confirm');
        await deleted;
        expect(fetch.mock.calls[2][0]).toBe('/api/request-traces/rules/3%2F..%2F..%2Fqueue/delete');
    });
});
