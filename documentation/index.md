# Ajajaj core documentation

For people building a shop on this core, or a plugin for one. Why the core is shaped the way it
is lives in [`docs/`](../docs/), which is the project's decision record; this is how to use it.

Every code block in these pages is quoted from a file the test suite compiles and runs, so a
block that drifts from its source fails the build (see
[how these pages are checked](../docs/implementation/documentation.md)). That is why the examples
live in the `Ajajaj\Tests\Docs\Example` namespace: put them in your own.

## How to extend it

- [Write a pipeline hook](how-to/write-a-pipeline-hook.md): change what the product listing
  returns, for whom, without touching core.
- [Decorate the price resolver](how-to/decorate-the-price-resolver.md): change every price the
  shop shows, in one place.
- [Answer availability from somewhere else](how-to/answer-availability-from-elsewhere.md): decide
  what can be sold by a rule core does not know.

## Reference

- [Problem types](reference/problem-types.md): the error `type`s a client can receive, and what
  to do about each.
- [Query parameters](reference/query-parameters.md): every query parameter each endpoint accepts.
- [Code sequences](reference/code-sequences.md): where generated codes come from.

The full HTTP contract, schemas included, is served by the running application: a browser
opening `/` is shown it, and `/openapi.json` is the OpenAPI document.
