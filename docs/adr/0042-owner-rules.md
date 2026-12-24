# ADR 0042: The owner's rules

- Status: Accepted
- Date: 2026-12-24

## Context

The owner knows things that no statement says, such as "Transfers to my savings account appear as QTX". The chat kept such explanations in its own notes file, which imports did not know and the owner could not see.

## Decision

A rule is one short text of the owner, for one source or for all, stored in their finance database. The owner manages rules on a page, or asks the chat, which saves, changes and deletes one only on request. The notes file of [ADR 0041](0041-hatfield-chat.md) keeps only wishes about how to answer. Existing notes are not moved.

During an import, the local model applies the rules and the description of the source, after the decision model has classified the rows:

- One request holds up to 100 different descriptions with their direction, and the facts. Repeated descriptions are asked once. It runs without reasoning and with temperature 0, because the category of an ambiguous rule such as "my work canteen" changed between runs otherwise.
- The model returns only the descriptions that a fact is about, with the number of the fact and what it settles. PHP accepts known descriptions, facts and options only.
- Such an answer replaces the one of the decision model, because the owner's word counts more than a guess. What the fact does not settle stays as it was.
- Without facts there is no request. Without a local model, or when all rules together are longer than 12,000 characters, imports do not use them, and the page says so. If the request fails, the drafts stay as they were.

A new rule does not change existing drafts. The owner can ask the chat to apply it to them. Importing the file again requires deleting the statement first, with all its transactions, including approved ones.

There is no pattern matching and there are no priorities.

## Why not the decision model

Measured on 83 invented and demo rows with 30 facts. 18 rows had a matching fact. The decision model ran once; the local model ran four times, before the last small change of its prompt. With the final prompt it settled 18 of 18 in three more runs:

| | Decision model with the facts | Local model |
|---|---|---|
| Rows settled as the fact says | 12 of 18 | 16 to 18 of 18 |
| Rows changed although no fact is about them | 8 | 0 |
| Time | 23 s for the whole classification | 4 to 12 s in addition to the classification |

The decision model also kept "groceries" for a shop that a rule calls the work canteen. With 5 facts the local model settled 6 of 6 rows, in 5 seconds without reasoning and in 76 seconds with `low` reasoning. The time depends on what else the server is doing.

## Consequences

Drafts can follow a wrong rule, so the owner still reviews them. A rule can depend on the name, the code and the direction of a transaction, not on its amount or date. A rule for all sources is applied to all, even if its text names an account; the source of the rule is what limits it.
