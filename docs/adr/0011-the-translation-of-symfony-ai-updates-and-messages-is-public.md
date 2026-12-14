# The translation of Symfony AI updates and messages is public

The bridge's translation of a Symfony AI run into AG-UI events leaves `AgentRun` for a
class of its own, `UpdateTranslator`, which any runner can use. One instance serves one
run: it takes each update the agent yields and gives the events a client expects, with
text messages opened and closed per model round, reasoning with its signature, tool calls
whether streamed or whole, and tool results with their activity and tool result
mappings. It keeps the run's transcript, for `MESSAGES_SNAPSHOT`. `AgentRun` uses it and
keeps what is its own: running the agent, checking it is prepared, the resume, the state
class and the interrupt activities. Its events do not change.

`MessagesFactory::fromMessageBag()` is the inverse of `MessageBagFactory::messageBag()`:
it turns a stored conversation into AG-UI messages with the same ids, for a server that
keeps the thread itself, which ADR 0004 leaves room for.

A tool result is told by the update's payload (a `ToolResult`, or the bridge's
`ExecutedTool`), not by its stage, because Symfony AI yields no update of its own when a
tool finishes: a runner with its own tool executor announces its results with any stage.

> Amends [0003](0003-the-bridge-adapts-the-agent-instead-of-decorating-it.md): a runner
> that drives the agent itself, such as a harness, translates its updates with
> `UpdateTranslator` instead of going through `AgUi`.

## Considered Options

- **Keeping the translation inside `AgentRun`**: another runner had to copy it, with the
  provider differences it absorbs, and the copies would drift.
- **Chunk events**, which the client expands: a shorter translator, but not the
  start, content and end events every client and stream reader understands.

## Consequences

- `UpdateTranslator` and `MessagesFactory` are public API; `MessageBagFactory`,
  `Transcript` and `AgentRun` stay internal.
- The translator carries the branches that absorb where providers differ under Symfony AI
  (reasoning that never starts, a signature after its block, tool calls that are not
  streamed); they go when Symfony AI evens them out.
