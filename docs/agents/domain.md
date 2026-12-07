# Domain Docs

How the engineering skills should consume this repo's domain documentation when exploring the codebase.

## Before exploring, read `GLOSSARY.md` and `docs/adr/`

The repo has a single context: one `GLOSSARY.md` at the root.

ADRs in `docs/adr/` record the few decisions that are hard to reverse and would surprise a reader: don't re-propose what they reject. Other decisions and their reasons live in GitHub issues and PR descriptions.

## Use the glossary's vocabulary

When your output names a domain concept (in an issue title, a refactor proposal, a hypothesis, a test name), use the term as defined in `GLOSSARY.md`. Don't drift to synonyms the glossary explicitly avoids.

If the concept you need isn't in the glossary yet, that's a signal: either you're inventing language the project doesn't use (reconsider) or there's a real gap (note it for `/domain-modeling`).
