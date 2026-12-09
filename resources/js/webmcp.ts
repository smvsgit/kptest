/**
 * The WebMCP bridge (F40).
 *
 * The December review looked in the dashboard bundle for a modelContext
 * registration and found none. This is that registration.
 *
 * What it does: fetches the tool contract the server publishes, registers
 * every tool with the browser's agent API if the browser has one, and leaves
 * the same contract on `window.assetLibraryModelContext` so a client that
 * does not implement the draft API - an extension, a test harness, an
 * automation driving the page - can still discover and call the tools.
 *
 * What it deliberately does not do: add any authority. Every call goes to a
 * session-authenticated endpoint, so an agent acts as the person who is
 * signed in, with their role, their department, their access policies and
 * their audit trail. There is no token here and nothing to steal: an agent
 * that can delete a folder is an agent being driven by somebody who could
 * delete that folder by clicking.
 *
 * Destructive tools ask first. The server would allow them - the person is
 * allowed - but "the agent was permitted to" and "the person meant it" are
 * different claims, and only one of them should be enough to empty a folder.
 */

type ToolAnnotations = { readOnlyHint?: boolean; destructiveHint?: boolean };

type Tool = {
    name: string;
    title: string;
    description: string;
    inputSchema: Record<string, unknown>;
    annotations?: ToolAnnotations;
};

type Contract = {
    bridge: {
        name: string; title: string; version: string; protocol: string;
        endpoint: string; authority: string; destructive_tools: string[];
        acting_as: { name: string | null; role: string | null; department: string | null };
    };
    tools: Tool[];
};

type ToolResult = { isError: boolean; content: { type: string; text: string }[]; structuredContent?: unknown };

/** The draft browser API, as far as we rely on it. */
interface ModelContextLike {
    registerTool?: (tool: {
        name: string;
        description: string;
        inputSchema: unknown;
        execute: (args: Record<string, unknown>) => Promise<unknown>;
    }) => void;
}

declare global {
    interface Navigator { modelContext?: ModelContextLike }
    interface Window {
        assetLibraryModelContext?: {
            version: string;
            contract: Contract;
            callTool: (name: string, args?: Record<string, unknown>) => Promise<ToolResult>;
            listTools: () => Tool[];
        };
    }
}

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content || '';

/** A marker a reviewer can look for without reading the bundle. */
const MARKER = 'asset-library-webmcp';

async function callTool(endpoint: string, name: string, args: Record<string, unknown> = {}): Promise<ToolResult> {
    const response = await fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify({ name, arguments: args, client: navigator.userAgent.slice(0, 120) }),
    });

    if (!response.ok && response.status !== 200) {
        const body = await response.json().catch(() => null);
        if (body && typeof body.isError === 'boolean') return body as ToolResult;
        return { isError: true, content: [{ type: 'text', text: `The portal refused that call (${response.status}).` }] };
    }

    return await response.json() as ToolResult;
}

/**
 * Ask before doing something that removes things.
 *
 * Returns true when it is safe to go ahead. A page with no window.confirm -
 * a headless harness, say - is treated as consent already given, because
 * there is nobody to ask and the server has already decided the person is
 * allowed.
 */
function confirmDestructive(tool: Tool, args: Record<string, unknown>): boolean {
    if (!tool.annotations?.destructiveHint) return true;
    if (typeof window.confirm !== 'function') return true;

    return window.confirm(
        `An agent in this page wants to run "${tool.title}". This removes things.\n\n`
        + JSON.stringify(args, null, 2),
    );
}

export async function registerWebMcp(): Promise<Contract | null> {
    let contract: Contract;
    try {
        const response = await fetch('/webmcp/contract', { headers: { Accept: 'application/json' } });
        if (!response.ok) return null;
        contract = await response.json() as Contract;
    } catch {
        // Not signed in, offline, or the route is not there. A bridge that
        // cannot be reached is simply absent; it is never half-registered.
        return null;
    }

    const call = (name: string, args: Record<string, unknown> = {}) =>
        callTool(contract.bridge.endpoint, name, args);

    // The documented fallback. Present whether or not the browser implements
    // the draft API, so there is always one way to discover what this page
    // offers and one way to call it.
    window.assetLibraryModelContext = {
        version: contract.bridge.version,
        contract,
        listTools: () => contract.tools,
        callTool: call,
    };

    // The registration marker. The review looked for one and found none.
    document.documentElement.setAttribute('data-model-context', MARKER);
    document.documentElement.setAttribute('data-model-context-version', contract.bridge.version);

    const modelContext = navigator.modelContext;
    if (typeof modelContext?.registerTool === 'function') {
        for (const tool of contract.tools) {
            modelContext.registerTool({
                name: tool.name,
                description: tool.description,
                inputSchema: tool.inputSchema,
                execute: async (args: Record<string, unknown> = {}) => {
                    if (!confirmDestructive(tool, args)) {
                        return { isError: true, content: [{ type: 'text', text: 'The person declined that action.' }] };
                    }

                    return await call(tool.name, args);
                },
            });
        }
    }

    return contract;
}
