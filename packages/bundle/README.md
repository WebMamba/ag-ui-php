AG-UI Bundle
============

Provides a tight integration of [AG-UI](https://docs.ag-ui.com) into the Symfony
full-stack framework: every [Symfony AI](https://symfony.com/doc/current/ai/index.html)
agent speaks AG-UI, Twig components become generative UI, and a Stimulus client
renders it all.

Installation
------------

```bash
composer require webmamba/ag-ui-bundle
```

Symfony AI is in beta: Composer installs it only if your `composer.json` allows it,
with `"minimum-stability": "beta"` or with each `symfony/ai-*` package it needs
required as `^1.0@beta`, as when you installed Symfony AI.

It brings [`webmamba/ag-ui`](https://github.com/WebMamba/ag-ui) (the protocol) and
[`webmamba/ag-ui-symfony-ai-bridge`](https://github.com/WebMamba/ag-ui-symfony-ai-bridge).
There is no configuration: every agent declared under `ai.agent` is ready to run over
AG-UI, and unchanged when called anywhere else.

Interrupt ids are signed with `kernel.secret` (`APP_SECRET`): every server that may run
a thread needs the same one.

Usage
-----

### The route picks the agent

Inject the agent by its name, and run it with `AgUi`:

```php
use AgUi\Bridge\SymfonyAi\AgUi;
use AgUi\Bundle\Http\AgUiResponse;
use AgUi\Run\RunAgentInput;
use Symfony\AI\Agent\AgentInterface;

#[Route('/agent', methods: ['POST'])]
public function __invoke(RunAgentInput $input, AgentInterface $navigator, AgUi $agUi): AgUiResponse
{
    return new AgUiResponse($agUi->run($input, $navigator));
}
```

`AgUiResponse` streams one Server-Sent Event per AG-UI event, and stops producing them
once the client is gone. The server keeps nothing between runs: the client sends the
whole thread every time.

### Shared state

Pass an object as `state`: it is filled from the run agent input before the run, tools
inject it like any service, and every change they make is sent to the client as a state
delta.

```php
final class PassagePlan
{
    /** @var list<string> */
    public array $waypoints = [];
}

#[AsTool('add_waypoint', 'Adds a waypoint to the passage.')]
final readonly class AddWaypoint
{
    public function __construct(private PassagePlan $plan) {}

    public function __invoke(string $name): string
    {
        $this->plan->waypoints[] = $name;

        return 'Added.';
    }
}

return new AgUiResponse($agUi->run($input, $navigator, state: $plan));
```

The model reads the state as JSON; implement `DescribesItself` to write what it reads
instead. A state the client sent that does not fit the class throws an
`InvalidStateException`, to turn into a 422.

### What the server knows

`#[AsAgentContext]` states a fact to the agent at the start of every run; it is read
again after each tool, and the model is told when it changed. `null` leaves it out.

```php
#[AsAgentContext('Interface theme')]
final class Theme
{
    public function __invoke(): ?string { /* ... */ }
}
```

On a method, it reads that method; `agent: 'navigator'` tells only that agent.

### Agent components

`#[AsAgentComponent]` exposes a Twig component to the model as a tool: its public
properties are the tool's parameters, and calling it renders the component on the
server and shows it in the conversation. `#[AgentIgnore]` keeps a property out.

```php
#[AsTwigComponent]
#[AsAgentComponent('Shows a mooring the skipper can reserve.')]
final class MooringCard
{
    public string $marina;
    public int $nights = 3;
}
```

A tool can return such an activity too, with `ComponentActivityFactory::create()`.

### Interrupts

A tool that needs a human decision implements `ResumableTool` and returns an
`Interrupt`: the run finishes with an interrupt outcome, and `resume()` is called in the
next run with the answer.

```php
#[AsTool('reserve_mooring', 'Reserves a mooring.')]
final readonly class ReserveMooring implements ResumableTool
{
    public function __construct(private ComponentActivityFactory $activities) {}

    public function __invoke(string $marina, int $nights): Interrupt
    {
        return Interrupt::confirmation("Reserve a mooring at $marina?")
            ->withActivity($this->activities->create('MooringCard', compact('marina', 'nights'), 'Asked the skipper.'));
    }

    public function resume(array $arguments, ResumeEntry $resume): string
    {
        return true === ($resume->payload['approved'] ?? false) ? 'Reserved.' : 'Declined.';
    }
}
```

The interrupt's id is signed: a client cannot resume a tool call the model never made,
nor change its arguments. `resume()` checks authorization as `__invoke()` would.

### More

* `RunContext` gives a tool the thread id, the run id and the props the client forwarded.
* A `ToolResultMapping` service adds events after a tool result, such as a `CUSTOM` event.

### In the browser

The bundle ships the AG-UI client for AssetMapper. `AgUiClient` holds the whole
protocol: create it once, in a module of yours, and import it wherever you need it.

```php
// importmap.php
'@webmamba/ag-ui-bundle' => ['path' => '@webmamba/ag-ui-bundle/index.js'],
```

```js
// assets/agent.js
import { AgUiClient } from '@webmamba/ag-ui-bundle';

export const agent = new AgUiClient({
    endpoint: document.querySelector('meta[name="ag-ui-endpoint"]').content,
});

agent.registerTool('get_position', { description: "The user's position." }, () => locate());
```

Every event has its own method, which returns the function that unsubscribes:

```js
import { agent } from '../agent.js';

export default class extends Controller {
    connect() {
        this.offs = [
            agent.onTextMessageContent(({ messageId, delta }) => this.append(messageId, delta)),
            agent.onStateChanged(({ state }) => this.refresh(state)),
            agent.onCustom({ theme_change: ({ value }) => this.theme(value) }),
        ];
    }

    disconnect() {
        this.offs.forEach((off) => off());
    }
}
```

* **Events**: `on<EventType>()` for each event of the stream (`onToolCallStart`),
  `onCustom()` for every `CUSTOM` event or for those an object names,
  `onStateChanged()`, `onMessagesChanged()` and `onActivityChanged()` for the whole
  state, messages and activity once changed, and `onEvent()` for all of them.
* **The conversation**: `send()`, `resume()`, `setState()`, `stop()`; `onUserMessage()`
  once a message is sent, `onBusy()` and `onIdle()` around the agent's work, `onError()`
  for what failed — `send()` and `resume()` do not reject. `agent.messages`,
  `agent.state`, `agent.interrupts` and `agent.busy` say where the conversation stands.

For the page, register the `ag-ui` Stimulus controller with your client: it attaches the
client to its element (`client.attach(element)`) and turns forms and buttons into calls.
`ag-ui-activities` shows the agent components.

```js
// assets/stimulus_bootstrap.js
import { agUiController } from '@webmamba/ag-ui-bundle';
import { agent } from './agent.js';

app.register('ag-ui', agUiController(agent));
```

```twig
<div data-controller="ag-ui">
    <form data-action="submit->ag-ui#send">
        <textarea data-ag-ui-target="input"></textarea>
    </form>
    <div data-controller="ag-ui-activities"></div>
</div>
```

* **DOM events**: on an attached element, `ag-ui:<event-type>` for each event
  (`ag-ui:tool-call-start`), `ag-ui:custom:<name>` for a `CUSTOM` event,
  `ag-ui:state-changed`, `ag-ui:activity-changed`, `ag-ui:user-message`, `ag-ui:busy`,
  `ag-ui:error` and `ag-ui:idle`. The element has `aria-busy` while the agent works.
* **Talking to the client from the page**: dispatch `ag-ui:send` (`{ message }`),
  `ag-ui:resume` (`{ interruptId, status?, payload? }`), `ag-ui:set-state` (`{ state }`)
  or `ag-ui:stop` anywhere in the document; or use the actions `ag-ui#send`,
  `ag-ui#resume`, `ag-ui#setState` (the event's detail is the state) and `ag-ui#stop`.
* **Answering an interrupt**: in the component the interrupt shows, a button with
  `data-action="ag-ui#resume"`; its other params are the payload
  (`data-ag-ui-approved-param="true"`).
* **Frontend tools**: an element with `data-ag-ui-tool="pick_date"`,
  `data-ag-ui-tool-description` and `data-ag-ui-tool-parameters` (a JSON Schema), inside
  an attached element, is a tool the browser runs, offered while it is on the page;
  answer its `ag-ui:tool-call:pick_date` event with `event.detail.respond(result)`.

Resources
---------

 * [AG-UI protocol](https://docs.ag-ui.com)
 * [Glossary](https://github.com/WebMamba/ag-ui-php/blob/main/CONTEXT.md) and [design decisions](https://github.com/WebMamba/ag-ui-php/tree/main/docs/adr)
 * [Passage Agent](https://github.com/WebMamba/demo-ag-ui), a demo application
 * [Report issues and send pull requests](https://github.com/WebMamba/ag-ui-php) in the main repository
