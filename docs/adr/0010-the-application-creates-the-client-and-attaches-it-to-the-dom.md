# The application creates the client and attaches it to the DOM

The application creates its `AgUiClient` once, when the page loads, in a module of its
own, and imports it wherever it needs it. The client holds all the logic and touches no
DOM; it says what happens through one method per event — `onTextMessageContent(handler)`,
`onRunFinished(handler)`… — each returning the function that unsubscribes. `onEvent()`
receives every event, and `onCustom()` every `CUSTOM` event, or those named by the keys
of the object it is given: `onCustom({ theme_change: …, 'turbo_agent.locale': … })`.

`client.attach(element)` plugs it into the page, as many times as there are parts of the
page that need it: everything it emits is dispatched on the element as an `ag-ui:` DOM
event (ADR 0008), the frontend tools declared by elements inside it are offered,
`aria-busy` is set on it while the agent runs, and `ag-ui:send`, `ag-ui:resume`,
`ag-ui:set-state` and `ag-ui:stop` dispatched anywhere in its document reach the client.
The `ag-ui` Stimulus controller is made for the application's client,
`agUiController(client)`, and registered by the application: it attaches the client to
its element and turns forms and buttons into calls (`ag-ui#send`, `ag-ui#resume`).

ADR 0008 made the controller create the client. The application's own controllers then
had to wait for it (`ag-ui:connect`), declared after it on the same element, and every
reaction went through a `data-action` — twenty of them for a chat — even in code that is
JavaScript anyway. An application wrote a mix of both, with no part fully in either.

## Considered Options

- **The bundle creates the client** from a `<meta name="ag-ui-endpoint">` and exports
  it, which keeps the controller registered by Symfony's `controllers.json`: no setup
  at all, but one client per page, built with the options the bundle reads, and no way
  to give it another `fetch` or `threadId`.
- **Subscribing with a string**, `client.on('text-message-content', …)`: one method,
  but a misspelt name subscribes to nothing, silently, and no editor completes it.
- **An outlet** to reach the controller's client: no order to respect, but still a
  client that only exists once a controller connected.

## Consequences

The bundle declares no `ag-ui` controller in its `package.json`: the application
registers `agUiController(client)` in its `stimulus_bootstrap.js`, and imports the
bundle from its importmap. `ag-ui-activities` still listens to the `ag-ui:` DOM events
of the `ag-ui` element around it, and stays registered by Symfony.

The client outlives the elements it is attached to: a Turbo visit keeps the thread, a
full page load starts a new one, and an element leaving the page no longer stops the
run. A controller subscribing in `connect()` unsubscribes in `disconnect()`. An element
attached inside another one dispatches each DOM event twice to their common ancestors.

`send()` and `resume()` no longer reject: what fails is emitted as `error`, then `idle`
once the agent is done, for both the JavaScript and the HTML side to read. The message
the user sent is emitted as `user-message`, so whatever shows it no longer has to read
the input before the client empties it.
