<?php

namespace App\Http\Controllers;

use App\Mcp\ToolDispatcher;
use App\Mcp\ToolRegistry;
use App\Services\AuditService;
use Illuminate\Http\Request;

/**
 * The WebMCP bridge: the same tools, offered to an agent in the browser (F40).
 *
 * The review found no registered WebMCP API and no browser-agent contract.
 * What was missing was not the tools - they have existed over MCP since
 * v19 - but a way for an agent running inside the page to discover and call
 * them.
 *
 * The important property is that this adds **no new authority**. These routes
 * sit behind the ordinary session, so a browser agent acts as the person who
 * is signed in, with their role, their department, their access policies and
 * their audit trail. There is no token, no service account and no separate
 * permission model: an agent that could delete a folder here is an agent
 * being driven by somebody who could delete that folder by clicking.
 *
 * The contract is published rather than described, so a client can read it at
 * runtime instead of being written against a document that drifts.
 */
class WebMcpController extends Controller
{
    /** The protocol revision the in-page bridge implements. */
    public const BRIDGE_VERSION = '1.0';

    public function __construct(private ToolDispatcher $dispatcher) {}

    /**
     * What a browser agent may do here, and how to ask.
     *
     * Read without a tool call, so an agent can decide whether this page is
     * worth engaging with before it does anything at all.
     */
    public function contract(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'bridge' => [
                'name' => config('branding.slug'),
                'title' => config('branding.portal_name'),
                'version' => self::BRIDGE_VERSION,
                // Named so a client knows what shape of call to make.
                'protocol' => 'webmcp-draft',
                'endpoint' => route('webmcp.call'),
                // Every call acts as this person. Published so an agent can
                // say whose authority it is borrowing.
                'acting_as' => [
                    'name' => $user?->name,
                    'role' => $user?->role,
                    'department' => $user?->department?->name,
                ],
                'authority' => 'session',
                'destructive_tools' => ToolDispatcher::DESTRUCTIVE,
            ],
            'tools' => $this->dispatcher->inventory(),
        ]);
    }

    /**
     * Run one tool as the signed-in person.
     *
     * Audited as a browser-agent call so the record distinguishes it from the
     * same person clicking - the action is equally theirs, but knowing an
     * agent made it is the kind of thing an audit is for.
     */
    public function call(Request $request, AuditService $audit)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'arguments' => 'nullable|array',
            // What the agent says it is. Recorded, never trusted.
            'client' => 'nullable|string|max:120',
        ]);

        $tool = ToolRegistry::find($data['name']);
        if (!$tool) {
            return response()->json($this->dispatcher->refuse('No such tool: '.$data['name'].'.'), 404);
        }

        $result = $this->dispatcher->call($data['name'], (array) ($data['arguments'] ?? []));

        $audit->log($request, 'webmcp.tool.called', null, 'Browser agent called a portal tool.', [
            'tool' => $data['name'],
            'writes' => (bool) $tool['writes'],
            'refused' => (bool) $result['isError'],
            'client' => $data['client'] ?? null,
        ]);

        return response()->json($result);
    }
}
