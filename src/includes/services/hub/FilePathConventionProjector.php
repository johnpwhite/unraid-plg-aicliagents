<?php
/**
 * <module_context>
 *     <name>FilePathConventionProjector</name>
 *     <description>Always-on "file-path convention" managed block (see
 *     docs/specs/AGENT_FILE_PATH_CONVENTION.md). Nudges every agent to always
 *     refer to a workspace file by its workspace-relative path (root files
 *     prefixed with `./`) so the terminal path-link feature
 *     (docs/specs/TMUX_PATH_LINKS.md) can linkify it — bare filenames are
 *     deliberately never linkified (too many prose false positives). Reuses
 *     InstructionProjector's fence machinery but under a DISTINCT fence
 *     (`aicli-file-paths`, NOT `aicli-hub`) and a DISTINCT ledger key
 *     (`aicli-file-paths-fence`), so it coexists independently of the
 *     Config-Hub global-instruction fence in the SAME file. Unlike the base
 *     class, desired() ignores its input entirely and always returns the one
 *     constant guidance block — this is policy, not user-configurable
 *     content, so it is projected unconditionally (see
 *     HubProjector::policyInstructionVendors()/projectPolicy()), never gated
 *     by instructions_enabledFor.</description>
 *     <dependencies>InstructionProjector, CodexProjector (fence helpers)</dependencies>
 *     <constraints>Idempotent: projecting twice yields a byte-identical file.
 *     PHP `self::CONST` binds to the DEFINING class, not the runtime class —
 *     current()/write() are overridden here (not merely inherited) so their
 *     `self::FENCE_*` references resolve to THIS class's fence/key constants
 *     instead of the base's `aicli-hub` ones. Never logs content (it's a
 *     fixed constant, but keep the discipline consistent with the base).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Hub;

class FilePathConventionProjector extends InstructionProjector {

    // Distinct fence + ledger key from the base class's aicli-hub fence —
    // these REDECLARE (not extend) the parent's same-named constants, which
    // PHP permits for class constants. Any method that must use these (rather
    // than the base's aicli-hub ones) has to be overridden below: self::FOO
    // resolves at the class where the *method body* is written, so simply
    // inheriting current()/write() from InstructionProjector would silently
    // keep reading/writing the aicli-hub fence.
    const FENCE_KEY   = 'aicli-file-paths-fence';
    const FENCE_OPEN  = '<!-- >>> aicli-file-paths managed — do not edit inside >>> -->';
    const FENCE_CLOSE = '<!-- <<< aicli-file-paths <<< -->';

    /**
     * DISTINCT ledger/state bookkeeping key from the co-located instruction
     * projector's ledgerKey() — both write into the SAME physical file
     * (absPath() still derives purely from relPath(), unchanged, so both
     * fences really do land in e.g. ~/.claude/CLAUDE.md) but each MUST own
     * a SEPARATE $state['projections'][...] ledger entry. HubProjector's
     * reconcileVendor() evicts any managed key its OWN current() call can't
     * see from the SHARED per-file entry's managedKeys/lastProjectedHash on
     * every reconcile — so two projectors reconciling one shared ledger
     * entry would repeatedly strip each other's fence out of the bookkeeping.
     * Traced consequence: a later legitimate hub-content change on the OTHER
     * fence would then look like a base-hash-less "unmanaged_conflict" drift
     * instead of a clean update, because the base hash it needs was just
     * evicted by this projector's own reconcile pass. Suffixing the ledger
     * key gives this projector its own bookkeeping row while still reading/
     * writing the identical on-disk file.
     */
    public function ledgerKey(): string {
        return parent::ledgerKey() . '#aicli-file-paths';
    }

    /**
     * The constant guidance body (single-sourced here; RulesFileFilePathProjector
     * reuses it verbatim for its fence-free dedicated file).
     */
    const BODY = <<<'MD'
**Referring to files**
Always write a path that the terminal and the web chat can turn into a clickable
link that opens in the editor. Never write a bare file name, and never shorten a
name with `…`.
- File INSIDE this workspace → its **workspace-relative path**:
  - Root-level file → prefix with `./` (e.g. `./README.md`, `./package.json`).
  - File in a subdirectory → relative path (e.g. `docs/specs/feature.md`,
    `src/index.ts`).
- File OUTSIDE this workspace (another repository, your home folder, a system
  file) → its **full absolute path** (e.g. `/mnt/user/other-repo/README.md`),
  or `~/…` for a file under your home (e.g. `~/.claude/CLAUDE.md`). A path that
  is relative to any other folder does not resolve, so it is not clickable.
This applies to casual mentions too, not only files you create for the user.
Write a path or a web address in normal text or in `inline code`. In a code block
the web chat makes no link. Write a web address in full, with `https://`, and never
as `localhost` or only an issue number: the person can read this on a phone.
MD;

    /**
     * #1261: the local-time paragraph, built from the setting Time zone for agents (TimezoneService::effective(): the
     * server zone by default, or the zone a person chose). A workspace can still override it with its own TZ variable,
     * so the text points at TZ as well.
     */
    public static function timeRule(string $zone): string {
        $zone = $zone !== '' ? $zone : 'UTC';
        return "**Times**\n"
            . "Give every time in the person's local time zone and name the zone (for example `08:53 AEDT`). The zone is "
            . $zone . " (the setting Time zone for agents); the TZ variable of your shell holds the zone of this workspace. "
            . "Never give UTC unless the person asks. A tool that returns Unix seconds or UTC: convert it first (`date -d @<seconds>`).";
    }

    /** The whole policy block: the file-path rule, then the local-time rule (#1261). */
    public static function body(?string $zone = null): string {
        if ($zone === null) {
            try { $zone = \AICliAgents\Services\TimezoneService::effective(); } catch (\Throwable $e) { $zone = 'UTC'; }
        }
        return self::BODY . "\n\n" . self::timeRule($zone);
    }

    /**
     * ALWAYS returns the constant block under the policy fence key — the
     * $servers argument (here, ['content' => ...]) is ignored entirely. This
     * is an always-on policy block, unlike the base class's content-gated
     * instruction fence, so it never returns [] (never removed by projection).
     */
    public function desired(array $servers): array {
        return [self::FENCE_KEY => self::FENCE_OPEN . "\n" . self::body() . "\n" . self::FENCE_CLOSE];
    }

    /** Overridden so self::FENCE_* resolve to THIS class's markers (see class docblock). */
    public function current(string $file, array $keys): array {
        if (!in_array(self::FENCE_KEY, $keys, true) || !is_file($file)) return [];
        $block = CodexProjector::extractFence((string)@file_get_contents($file), self::FENCE_OPEN, self::FENCE_CLOSE);
        return $block === null ? [] : [self::FENCE_KEY => $block];
    }

    /** Overridden so self::FENCE_* resolve to THIS class's markers (see class docblock). */
    public function write(string $file, array $set, array $remove): bool {
        $raw = is_file($file) ? (string)@file_get_contents($file) : '';
        if (array_key_exists(self::FENCE_KEY, $set)) {
            $raw = CodexProjector::replaceOrAppendFence($raw, (string)$set[self::FENCE_KEY], self::FENCE_OPEN, self::FENCE_CLOSE);
        } elseif (in_array(self::FENCE_KEY, $remove, true)) {
            $raw = CodexProjector::stripFence($raw, self::FENCE_OPEN, self::FENCE_CLOSE);
        } else {
            return true; // nothing to do
        }
        return $this->atomicWrite($file, $raw);
    }
}
