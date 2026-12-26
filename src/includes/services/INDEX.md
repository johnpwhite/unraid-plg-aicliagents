# AICliAgents Atomic Services: Semantic Index

This directory contains the core business logic of the AICliAgents plugin, decomposed into atomic, stateless, and semantically indexed service classes.

## Service Registry

| Service | Responsibility | Constraints |
| :--- | :--- | :--- |
| `LogService.php` | Handles centralized plugin logging (rotation, trace tags, JSONL option — #1370). | Supports syslog & debug log. Only dep: TraceContext. |
| `TraceContext.php` | Per-request trace-correlation id (R-06 #1370): AJAX → PHP → shell → queue join key. | < 60 lines. Dependency-free, static only. |
| `ConfigService.php` | Persists plugin settings to Flash. | < 150 lines. Handles Nginx proxy generation. |
| `ChatThemesService.php` | Keeps the eight ready chat palettes and validates, saves and removes up to 30 own profiles. | Only seven `#rrggbb` colours reach a style; profile writes use a RAM lock and atomic Flash write. |
| `ChatThemePalette.php` | Owns the fixed chat palettes and the plain contrast warnings. | Seven colours per profile; ready profiles are read-only. |
| `ChatThemeProfileStore.php` | Reads and writes checked chat profiles on Flash. | Uses a TMPFS lock, atomic rename and a kept-aside copy of broken JSON. |
| `TimezoneService.php` | The TZ value for every agent launch (docs/specs/AGENT_TIMEZONE.md): the setting `agent_timezone`, the Unraid zone, the workspace TZ override. | Static only. Reads files, writes none. |
| `ProcessManager.php` | Manages tmux sessions and agent PIDs. | < 150 lines. Handles clean termination. |
| `TerminalGenerationService.php` | Identifies the current per-session ttyd generation for browser reconnect recovery. | Read-only; PID plus `/proc` start time prevents PID-reuse collisions. |
| `Opencode2ModelCatalogReader.php` | Reads OpenCode 2 model names, variants and context limits from its database, then the old JSON file. | Read-only SQLite, 500 ms busy timeout, bounded unpacking, digest-named RAM cache. |
| `InitService.php` | Scaffolds directories and plugin state. | < 100 lines. Runs on every boot/install. |
| `PermissionService.php` | Enforces UID/GID and chmod safety. | < 100 lines. Focuses on RAM/Flash security. |
| `AgentRegistry.php` | Manages the dynamic agent manifest. | < 150 lines. Handles versioning & discovery. |
| `ConversationExportService.php` | Exports a workspace conversation to a text file in its task folder. | Reads through WebChatService; writes atomically with mode 0600. |
| `AgentSwitchService.php` | Options and execution of switching a workspace to another agent. | Reuses TerminalHandler close/start path. |
| `StorageMountService.php` | Handles ZRAM mounts and image locking/unlocking. | < 150 lines. Focuses strictly on mounting operations. |
| `StorageMetricsService.php` | Provides status and usage statistics for agent and home storage. | < 150 lines. |
| `StorageMigrationService.php` | Handles volume resizing and path migrations. | < 150 lines. |
| `StorageTargetService.php` | S-11 (#1355): read-only ranked enumeration of persistence targets (pools/appdata/UD/array/user/flash via probeTarget) + shared per-kind preflight validation. | READ-ONLY; candidates capped at 12; AICLI_DISKS_INI/AICLI_SHARES_INI/AICLI_MNT_ROOT/AICLI_ITEST_MOUNTED_PATHS test hooks. |
| `HistoryStoreService.php` | Boot disk space R6 (#539): where each registered agent keeps its conversation history, the size per agent, and the sessions older than N days. | READ-ONLY; one entry for each agent (a test fails for a new agent without one); skips links, files changed in 24 h and open files. |
| `MoveHistoryStep.php`, `NoMoveHistoryStep.php`, `RegistryMoveHistoryStep.php`, `WorkspaceMoveHistory.php` | Workspace move #982, slices 2+3 joined: the install-side history step (settings-driven, resume records, undo) and the source/pre-check helpers. | Only `RegistryMoveHistoryStep` writes resume records of a moved workspace; the setting `move_carry_history` (person-only) turns it off. |
| `WorkspaceMoveArrive.php`, `WorkspaceMoveRetire.php`, `WorkspaceMoveArchive.php`, `WorkspaceMoveRecovery.php`, `WorkspaceMoveProgress.php`, `WorkspaceMoveQuiesce.php` | Workspace move #982 slice 4: phase 6 on the target (start, verify, confirm), phase 7 on the source (archive, "Moved to", Relay forward), roll-back, supervisor recovery, the status view and the tray row, the real quiesce hook. | The live folder goes only after the archive is verified; the target never keeps a running copy next to the source; the archive period (`move_keep_days`) is a person-only setting. |
| `HistoryCarry.php` and `HistoryCarry*.php` | Workspace move #982 slice 3: the chat-history carry (adapters: `extract`, `place`, `verify`, `remove`). One adapter for each agent kind (`extract` on the source, `place` and `verify` on the target) and `HistoryCarryRegistry`, a carry decision for every registered agent. | Only the rows or files of the moved conversation; never a login file or login table (`HistoryCarryGuard`); a database agent needs the same agent version; no live config read (plain array contexts). |
| `HistoryMoveService.php` | Boot disk space R6 (#539): move old sessions to a pool folder (copy, check size and SHA-256, then remove) and bring them back. | Write-ahead log `MOVED.wal`, list `MOVED.json`; never replaces a file in the home; refuses when the array is stopped. |
| `HistoryJobService.php` | Boot disk space R6 (#539): the supervisor ops `historymove` and `historyback` (options, progress, result files; tray text). | State files in `/tmp/unraid-aicliagents/history` (`AICLI_HISTORY_STATE_DIR` in tests). |
| `MeasureDeadline.php` | Boot disk space (#552): one deadline for the whole background measurement; caps each command timeout by the time left. | Env `AICLI_BOOT_SPACE_DEADLINE` (seconds, default 300, at least 5). |
| `OldVersionsJobService.php` | Boot disk space R4 (#552): the supervisor op `removeold` (Remove old versions; options, progress, result files; tray text). | State files in `/tmp/unraid-aicliagents/old-versions` (`AICLI_OLD_VERSIONS_STATE_DIR` in tests). |
| `BootArchiveService.php` | Boot disk space R8 (#724): finds, archives (copy, SHA-256, manifest, then remove) or removes the quarantine folder, data of deleted OpenCode workspaces and large Codex logs of a plain home. | Background only: walks folders. Never touches a workspace in the list or the favourites, or a file a process holds open. Never makes a top-level folder on a pool. |
| `BootArchiveJobService.php` | Boot disk space R8 (#724): the detached job behind Archive… and Remove (options and result files, Activity tray entry). | State files in `/tmp/unraid-aicliagents/boot-archive` (`AICLI_BOOT_ARCHIVE_STATE_DIR` in tests). The request only queues. |
| `ValidationService.php` | Centralized input validation and sanitization. | < 150 lines. Pure validation, no I/O. |
| `RedactionService.php` | Fail-closed layered redaction for the support bundle (R-08 #1371). | Verbatim value match (never regex); never logs values; AICLI_SECRETS_VAULT/DIR test hooks. |
| `DiagnosticsService.php` | Redacted support bundle zip + ≤3KB share summary + known-issues match (R-08 #1371). | Allowlist-only sections; redaction self-test aborts the build; feed fetched only on explicit action. |
| `HealthService.php` | Proactive health checks (9 ok/warn/fail checks, worst-of overall) + 60s tmpfs cache + deduped degradation notify (R-09/R-14 #1372). | Cheap checks only (cached sweeps/ledgers/tick files); pure eval* decision seams; AICLI_RUNTIME_DIR / AICLI_HEALTH_TTL_S / AICLI_NOTIFY_SCRIPT test hooks. |
| `hub/HubStore.php` | Config Hub canonical store (mcp.json + state.json ledger). | Static. Never logs env values. AICLI_HUB_STATE_DIR test hook. |
| `hub/Transpiler.php` | Pure canonical-MCP → Codex TOML / Goose YAML transpilers. | Pure static, deterministic output, no I/O. |
| `hub/VendorProjector.php` | Abstract base for per-vendor MCP projectors (+ JsonMcpProjector). | Managed keys only; AtomicWriteService writes. |
| `hub/HubProjector.php` | Projection orchestrator: projectAll / detectDrift / resolveDrift. | Three-way drift; requires mounted home (no implicit mount). |
| `hub/*Projector.php` | Claude/Gemini/Qwen/Opencode/Copilot/Codex/Goose vendor projectors. | One vendor file each; user keys never touched. |
| `hub/GitHomeService.php` | Git-backed home config, opt-in (H-04 #1365): deny-by-default .gitignore, debounced auto-commit, per-file restore, explicit push. | proc_open array form only; takes the persistHome bake interlock; PAT via GIT_ASKPASS env (never argv/disk/logs). AICLI_HUB_GIT_TEST_ENABLED / AICLI_HUB_GIT_DEBOUNCE_S test hooks. |

## Architectural Rules
1. **Atomaticity**: Files MUST stay under 150 lines.
2. **XML Docblocks**: Every service MUST start with a `<module_context>` block for LLM indexing.
3. **Statelessness**: Prefer static methods or pass dependencies explicitly to avoid side-effects.
4. **UI Separation**: Pure UI logic is now offloaded to `src/includes/ui/`.
