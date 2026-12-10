# AI notes

Tools I used: Mistral Vibe (Mistral AI's coding agent) on my Laravel project with Laravel Boost installed. It wrote code, tests and analysis; I reviewed every change, made my own edits, and decided every commit.

## The prompts that mattered most

### 1.
What I asked:
I told it to replace the command options with a multiple choice for the scenario and a question for the event count, and to stop asking for a URL. I simplified the command signature myself, removing most of its attributes by hand.

What it gave me:
The `choice()` and `ask()` implementation, with re-asking validation for the count and the endpoint ID.

What I kept, changed or threw away, and why:
Kept the implementation, changed the wording (my "What is your test endpoint ID?" question), and later flattened the per-scenario intervals to 1 second once my live runs proved the extra seconds unnecessary.

### 2.
What I asked:
"Artisan command that fires a GameCompleted domain event, listener dispatches, sync delivery with your own retry loop."

What it gave me:
The full pipeline in one pass: migrations, models, HMAC signer, retrying dispatcher with backoff, event + listener, and tests including a known-answer test against the signature vector in the brief.

What I kept, changed or threw away, and why:
Kept most of it, then reshaped it myself: UUID `BaseModel`, enum casts for event type and status, explicit factory methods. The AI implemented; the design decisions were mine.

### 3.
What I asked:
After running all four scenarios live, I gave it my database rows and asked it to review — plus pointed questions on `shouldRetry`, the singleton signer, `duration_ms` rounding and the `Retry-After` property.

What it gave me:
A per-scenario review of my delivery log, an explanation of why `/slow` failing is correct (10s answer vs the mandated 5s timeout), and a proposal to make `Retry-After` stateless.

What I kept, changed or threw away, and why:
Kept the stateless refactor. Threw away its derived per-scenario intervals (4s/3s) — my own run data proved 1 second is enough, since sequential delivery already spaces retries.

### 4.
What I asked:
Debug the slow endpoint: its log showed 200 while my side failed after 5s. Once I understood (my own 10s vs 11s experiment), I told it to make the timeout dynamic — no class, one variable fed by the backoff config — and the pause between attempts should be the server's Retry-After, otherwise a fixed 1 second.

What it gave me:
The diagnosis — the timeout is a budget for the whole request, so the ~10.4s answer beats a 10s timeout while both logs are true — then `timeoutForAttempt()` (base + backoff: 5s, 6s, 10s, 15s, 15s), unit tests that caught a real empty-backoff deprecation, and the Retry-After-else-1s pause.

What I kept, changed or threw away, and why:
Kept the diagnosis, the schedule, the tests and the pause logic. Overruled its pushback to keep the mandated 5s and threw away its `TimeoutPolicy` class and `delayBefore()` helper (inlined the wait myself). Raised the budget to 5 after my live run, dropped the `?:` operator, committed.

## One thing the AI got wrong
What it was, and how I noticed:
Its target URL generation appended the scenario as a suffix for every scenario, producing `.../hooks/<id>/hook` for the normal endpoint — and it never asked for my endpoint ID. The requirement's table says the normal hook answers at the plain `.../hooks/<id>` URL with no suffix. I caught it by re-reading the endpoint table in the brief.

## Where I didn't use AI, and why
- Planning and reviewing — I decided the order of the work and reviewed each layer of the change myself before accepting it.
- My manual code edits — the UUID `BaseModel`, the command signature cleanup, the user ID question wording, the simplified intervals — so the code speaks in my voice.
- The live runs and reading the results — I ran all four scenarios against the real endpoint and checked the database myself; the presentation is based on my own observations.
- This round's hand edits — the `dd()` check, flattening `delayBefore()` away, my backoff default change, the 5-attempt call. The escalation design and every override of the AI's advice were mine.
