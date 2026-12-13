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
        const [tool] = registerTool.mock.calls.map(([tool]) => tool);

        expect(tool.name).toBe('spyglass_request_traces');
        expect(tool.annotations.readOnlyHint).toBe(true);

        const fetch = respond('{"items":[]}');
        await tool.execute({ scope: 'acme', limit: 5 }, call);
        await tool.execute({ uuid: 'a/b', scope: 'acme' }, call);
        expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/api/request-traces?format=agent&scope=acme&limit=5', '/api/request-traces/a%2Fb?format=agent']);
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
});
