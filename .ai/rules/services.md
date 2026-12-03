---
paths:
  - 'app/Services/**'
---

# Services

## Lock the Game/Campaign row before participant rows
When a flow needs both the entity (Game/Campaign) row and participant rows, lockForUpdate() the entity row FIRST, then participant rows — the canonical order everywhere (WaitlistService::promoteNext, ParticipantLifecycle::acceptInvitation, ProcessDiscordLeave). depart()'s cascade re-locks the entity then the first waitlisted row, so participant-first ordering deadlocks (AB-BA) against concurrent promotions; PG kills the victim and the whole leave rolls back. See HandlesWaitlist::leaveWaitlist and removeFromBench for the pattern. Do NOT defer the cascade with DB::afterCommit — a deferred leave escapes the caller's lock ordering and re-opens the AB-BA window the immediate cascade closes. (Correction, 2026-12-02 / M086: the old claim "afterCommit callbacks never fire inside the test suite's DatabaseTransactions wrapper" is FALSE on this tree — verified with probe 6ac1a7d2. Callbacks fire immediately when only the wrapper is open, attach to a nested DB::transaction() and run when it commits back to level 1, and are dropped on a nested rollback. So a green suite cannot catch a wrongly-deferred write; review must.)
