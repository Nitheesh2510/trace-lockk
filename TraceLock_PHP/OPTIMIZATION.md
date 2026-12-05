# TraceLock optimization upgrade

This branch applies the source-aware optimization to commit f84aab26. Existing private config.php is untouched.

## Deployment and rollback

Back up the database and stop the old application before deploying all changed files together. MySQL creates tracelock_events_v3 and migrates historical audit events out of tracelock_state_v2 in an InnoDB transaction. The account requires CREATE, SELECT, INSERT and UPDATE. Test against a staging database first. Do not run old and new code against the same database. To roll back, restore the old code AND the pre-upgrade database backup. Investigate migration conflicts rather than deleting data.

Docker requires explicit TRACELOCK_DB_PASS, TRACELOCK_DB_ROOT_PASS and TRACELOCK_ADMIN_HASH in a private .env. Single-quote bcrypt hashes. Existing DB volumes retain their original credentials.

## Verification

Run PHP lint, test_firewall_pdf.php with zend.assertions=1, test_optimized_storage.php and tests/test_http.py before merging. The latter uses isolated test configuration. MySQL integration must pass on a disposable database before migration.

## Scope

The firewall directly looks up signature IDs and indexes disclosure history by session and recipient. Candidates remain quarantined until administrator validation and approval. Dashboard polling is consolidated and revision-based. MySQL uses incremental event insertion, but still serializes security writes through the compact state row. File mode still loads full state. General trusted intent binding, independently signed audit anchors, rate limiting and provider-output inspection are follow-up work. Core operations remain sandboxed. No new evaluator score or hosting performance is claimed.
