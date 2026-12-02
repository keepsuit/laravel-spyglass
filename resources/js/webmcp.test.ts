import { afterEach, describe, expect, it, vi } from 'vitest';
import { registerTools } from './webmcp';

afterEach(() => {
    delete (document as { modelContext?: unknown }).modelContext;
});

describe('registerTools', () => {
    it('does nothing without WebMCP', () => {
        expect(() => registerTools(['overview', 'queue'], () => {})()).not.toThrow();
    });

    it('registers the tools of the enabled modules, and unregisters them on cleanup', async () => {
        const registerTool = vi.fn((_tool: { name: string; annotations: { readOnlyHint: boolean } }, _options: { signal: AbortSignal }) => Promise.resolve());
        (document as { modelContext?: unknown }).modelContext = { registerTool };

        const cleanup = registerTools(['overview', 'queue', 'logs'], () => {});
        const tools = registerTool.mock.calls.map(([tool]) => tool);

        expect(tools.map((tool) => tool.name)).toEqual(['spyglass_status', 'spyglass_failed_jobs', 'spyglass_retry_job', 'spyglass_forget_job', 'spyglass_search_logs']);
        expect(tools.filter((tool) => !tool.annotations.readOnlyHint).map((tool) => tool.name)).toEqual(['spyglass_retry_job', 'spyglass_forget_job']);

        const fetch = vi.fn(async (_url: string) => new Response('{"items":[]}', { headers: { 'Content-Type': 'application/json' } }));
        globalThis.fetch = fetch as unknown as typeof globalThis.fetch;
        await (tools[4] as unknown as { execute: (input: object) => Promise<unknown> }).execute({ level: 'error', scope: '' });
        expect(fetch.mock.calls[0][0]).toBe('/api/logs?format=agent&level=error');

        cleanup();
        expect(registerTool.mock.calls.every(([, options]) => options.signal.aborted)).toBe(true);
    });

    it.each([
        ['cancel', 0],
        ['confirm', 1],
    ])('posts a write only once the user confirms: %s', async (choice, posts) => {
        const registerTool = vi.fn((_tool: { name: string; execute: (input: object) => Promise<unknown> }) => {});
        (document as { modelContext?: unknown }).modelContext = { registerTool };
        const fetch = vi.fn(async () => new Response('{"outcome":"done","message":null}', { headers: { 'Content-Type': 'application/json' } }));
        globalThis.fetch = fetch as unknown as typeof globalThis.fetch;
        // Missing in jsdom.
        HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
            this.open = true;
        };
        HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement, value?: string) {
            this.returnValue = value ?? '';
            this.open = false;
            this.dispatchEvent(new Event('close'));
        };
        const onWrite = vi.fn();

        registerTools(['overview', 'queue'], onWrite);
        const retry = registerTool.mock.calls.map(([tool]) => tool).find((tool) => tool.name === 'spyglass_retry_job')!;
        const result = retry.execute({ uuid: 'a<b>' });

        const dialog = document.querySelector('dialog')!;
        expect(dialog.textContent).toContain('Retry failed job a<b>?');
        dialog.close(choice);

        expect(await result).toEqual(posts ? { outcome: 'done', message: null } : { done: false, message: 'The user declined.' });
        expect(fetch).toHaveBeenCalledTimes(posts);
        expect(onWrite).toHaveBeenCalledTimes(posts);
        expect(document.querySelector('dialog')).toBeNull();
    });
});
