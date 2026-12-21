<?php
/**
 * Shared election countdown strip.
 * Shows a live countdown to the start and end of the application window,
 * Vote Session 1, and Vote Session 2, using the times the Chief Registrar sets.
 */

if (!function_exists('formatCountdownDuration')) {
    function formatCountdownDuration(int $seconds): string {
        if ($seconds <= 0) return '0s';
        $days    = intdiv($seconds, 86400);
        $hours   = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs    = $seconds % 60;
        if ($days > 0) {
            return $days . 'd ' . sprintf('%02dh %02dm %02ds', $hours, $minutes, $secs);
        }
        if ($hours > 0) {
            return sprintf('%02dh %02dm %02ds', $hours, $minutes, $secs);
        }
        if ($minutes > 0) {
            return sprintf('%02dm %02ds', $minutes, $secs);
        }
        return $secs . 's';
    }
}

if (!function_exists('getElectionCountdownPhases')) {
    function getElectionCountdownPhases(?array $election, bool $applicationsOpen): array {
        if (!$election) return [];
        $parse = static function ($value): int {
            $text = trim((string)$value);
            if ($text === '') return 0;
            $ts = strtotime($text);
            return $ts === false ? 0 : (int)$ts;
        };
        $voteSession = (string)($election['vote_session'] ?? 'none');

        return [
            [
                'key'          => 'applications',
                'short'        => 'Applications',
                'label'        => 'Candidate Applications',
                'icon'         => 'file-text',
                'start'        => $parse($election['app_open_start'] ?? ''),
                'end'          => $parse($election['app_open_end'] ?? ''),
                'active'       => $applicationsOpen,
                'completed'    => false,
                'start_verb'   => 'Applications open in',
                'end_verb'     => 'Applications close in',
                'open_text'    => 'Applications are open. No closing time is set.',
                'closed_text'  => 'Applications are closed.',
            ],
            [
                'key'          => 'session1',
                'short'        => 'Session 1',
                'label'        => 'Vote Session 1 — Delegates',
                'icon'         => 'vote',
                'start'        => $parse($election['session1_start_time'] ?? ''),
                'end'          => $parse($election['session1_end_time'] ?? ''),
                'active'       => $voteSession === 'session1',
                'completed'    => in_array($voteSession, ['session1_closed', 'session2', 'session2_closed'], true),
                'start_verb'   => 'Session 1 opens in',
                'end_verb'     => 'Session 1 closes in',
                'open_text'    => 'Session 1 is open. No closing time is set.',
                'closed_text'  => 'Session 1 has ended.',
            ],
            [
                'key'          => 'session2',
                'short'        => 'Session 2',
                'label'        => 'Vote Session 2 — Big Six',
                'icon'         => 'star',
                'start'        => $parse($election['session2_start_time'] ?? ''),
                'end'          => $parse($election['session2_end_time'] ?? ''),
                'active'       => $voteSession === 'session2',
                'completed'    => $voteSession === 'session2_closed',
                'start_verb'   => 'Session 2 opens in',
                'end_verb'     => 'Session 2 closes in',
                'open_text'    => 'Session 2 is open. No closing time is set.',
                'closed_text'  => 'Session 2 has ended.',
            ],
        ];
    }
}

if (!function_exists('getCountdownPhaseState')) {
    function getCountdownPhaseState(array $phase, ?int $now = null): array {
        $now       = $now ?? time();
        $start     = (int)($phase['start'] ?? 0);
        $end       = (int)($phase['end'] ?? 0);
        $active    = !empty($phase['active']);
        $completed = !empty($phase['completed']);

        if ($active) {
            if ($end > $now) {
                $left = $end - $now;
                return [
                    'state'   => 'closing',
                    'badge'   => 'LIVE',
                    'seconds' => $left,
                    'text'    => ($phase['end_verb'] ?? 'Closes in') . ' ' . formatCountdownDuration($left),
                ];
            }
            return [
                'state'   => 'open',
                'badge'   => 'LIVE',
                'seconds' => 0,
                'text'    => $phase['open_text'] ?? 'Open. No closing time is set.',
            ];
        }
        if ($completed || ($end > 0 && $end <= $now)) {
            return [
                'state'   => 'closed',
                'badge'   => 'ENDED',
                'seconds' => 0,
                'text'    => $phase['closed_text'] ?? 'Ended.',
            ];
        }
        if ($start > $now) {
            $left = $start - $now;
            return [
                'state'   => 'upcoming',
                'badge'   => 'UPCOMING',
                'seconds' => $left,
                'text'    => ($phase['start_verb'] ?? 'Starts in') . ' ' . formatCountdownDuration($left),
            ];
        }
        if ($start > 0 && $start <= $now) {
            return [
                'state'   => 'waiting',
                'badge'   => 'WAITING',
                'seconds' => 0,
                'text'    => 'Start time reached — waiting to open.',
            ];
        }
        if ($end > $now && $end > 0) {
            $left = $end - $now;
            return [
                'state'   => 'upcoming',
                'badge'   => 'SCHEDULED',
                'seconds' => $left,
                'text'    => ($phase['end_verb'] ?? 'Closes in') . ' ' . formatCountdownDuration($left),
            ];
        }
        return [
            'state'   => 'unscheduled',
            'badge'   => 'NO DATE',
            'seconds' => 0,
            'text'    => 'No date is set yet.',
        ];
    }
}

if (!function_exists('renderElectionCountdowns')) {
    function renderElectionCountdowns(?array $election, bool $applicationsOpen, string $title = 'Election Countdowns'): string {
        $phases = getElectionCountdownPhases($election, $applicationsOpen);
        if (!$phases) return '';

        static $assetsRendered = false;
        $now = time();
        ob_start();
        ?>
        <?php if (!$assetsRendered): $assetsRendered = true; ?>
        <style>
        .seku-cd-wrap{margin:0 0 20px;padding:16px 18px;border-radius:14px;background:#fff;border:1px solid #dbe3ec;box-shadow:0 4px 16px rgba(11,42,74,.06)}
        .seku-cd-head{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:800;color:#0b2a4a;margin-bottom:12px}
        .seku-cd-head i{width:16px;height:16px;color:#0b2a4a}
        .seku-cd-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
        .seku-cd-card{position:relative;border:1px solid #e2e8f0;border-left:4px solid #94a3b8;border-radius:11px;padding:12px 14px;background:#f8fafc}
        .seku-cd-card[data-state="closing"],.seku-cd-card[data-state="open"]{border-left-color:#16a34a;background:#f0fdf4}
        .seku-cd-card[data-state="upcoming"]{border-left-color:#2563eb;background:#eff6ff}
        .seku-cd-card[data-state="closed"]{border-left-color:#6b7280;background:#f3f4f6}
        .seku-cd-card[data-state="waiting"]{border-left-color:#d97706;background:#fffbeb}
        .seku-cd-top{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px}
        .seku-cd-name{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:#334155}
        .seku-cd-name i{width:13px;height:13px}
        .seku-cd-badge{font-size:9px;font-weight:800;letter-spacing:.5px;padding:3px 8px;border-radius:20px;background:#e2e8f0;color:#475569;white-space:nowrap}
        .seku-cd-card[data-state="closing"] .seku-cd-badge,.seku-cd-card[data-state="open"] .seku-cd-badge{background:#16a34a;color:#fff}
        .seku-cd-card[data-state="upcoming"] .seku-cd-badge{background:#2563eb;color:#fff}
        .seku-cd-card[data-state="waiting"] .seku-cd-badge{background:#d97706;color:#fff}
        .seku-cd-clock{font-size:16px;font-weight:800;color:#0b2a4a;line-height:1.3;font-variant-numeric:tabular-nums}
        .seku-cd-card[data-state="closed"] .seku-cd-clock,.seku-cd-card[data-state="unscheduled"] .seku-cd-clock{font-size:13px;color:#475569}
        .seku-cd-card[data-state="open"] .seku-cd-clock{font-size:13px}
        .seku-cd-meta{font-size:10px;color:#64748b;margin-top:6px;line-height:1.5}
        </style>
        <?php endif; ?>
        <div class="seku-cd-wrap" role="status" aria-live="polite">
            <div class="seku-cd-head"><i data-lucide="timer"></i> <?= htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            <div class="seku-cd-grid">
                <?php foreach ($phases as $phase):
                    $state = getCountdownPhaseState($phase, $now);
                    $openText = $phase['start'] ? date('D, j M Y, g:i A', $phase['start']) : 'Not set';
                    $closeText = $phase['end'] ? date('D, j M Y, g:i A', $phase['end']) : 'Not set';
                ?>
                <div class="seku-cd-card" data-cd-phase
                     data-key="<?= htmlspecialchars($phase['key'], ENT_QUOTES) ?>"
                     data-state="<?= htmlspecialchars($state['state'], ENT_QUOTES) ?>"
                     data-start="<?= (int)$phase['start'] ?>"
                     data-end="<?= (int)$phase['end'] ?>"
                     data-active="<?= !empty($phase['active']) ? '1' : '0' ?>"
                     data-completed="<?= !empty($phase['completed']) ? '1' : '0' ?>"
                     data-start-verb="<?= htmlspecialchars($phase['start_verb'], ENT_QUOTES) ?>"
                     data-end-verb="<?= htmlspecialchars($phase['end_verb'], ENT_QUOTES) ?>"
                     data-open-text="<?= htmlspecialchars($phase['open_text'], ENT_QUOTES) ?>"
                     data-closed-text="<?= htmlspecialchars($phase['closed_text'], ENT_QUOTES) ?>">
                    <div class="seku-cd-top">
                        <span class="seku-cd-name"><i data-lucide="<?= htmlspecialchars($phase['icon'], ENT_QUOTES) ?>"></i> <?= htmlspecialchars($phase['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                        <span class="seku-cd-badge" data-cd-badge><?= htmlspecialchars($state['badge'], ENT_QUOTES) ?></span>
                    </div>
                    <div class="seku-cd-clock" data-cd-clock data-tick><?= htmlspecialchars($state['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                    <div class="seku-cd-meta">Opens: <?= htmlspecialchars($openText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><br>Closes: <?= htmlspecialchars($closeText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ($assetsRendered): ?>
        <script>
        (function () {
            if (window.__sekuCountdownStarted) return;
            window.__sekuCountdownStarted = true;
            function fmt(secs) {
                if (secs <= 0) return '0s';
                var d = Math.floor(secs / 86400);
                var h = Math.floor((secs % 86400) / 3600);
                var m = Math.floor((secs % 3600) / 60);
                var s = secs % 60;
                function p(n) { return n < 10 ? '0' + n : '' + n; }
                if (d > 0) return d + 'd ' + p(h) + 'h ' + p(m) + 'm ' + p(s) + 's';
                if (h > 0) return p(h) + 'h ' + p(m) + 'm ' + p(s) + 's';
                if (m > 0) return p(m) + 'm ' + p(s) + 's';
                return s + 's';
            }
            function tick() {
                var now = Math.floor(Date.now() / 1000);
                var cards = document.querySelectorAll('[data-cd-phase]');
                for (var i = 0; i < cards.length; i++) {
                    var card = cards[i];
                    var start = parseInt(card.dataset.start || '0', 10);
                    var end = parseInt(card.dataset.end || '0', 10);
                    var active = card.dataset.active === '1';
                    var completed = card.dataset.completed === '1';
                    var state, badge, text;
                    if (active) {
                        if (end > now) { state = 'closing'; badge = 'LIVE'; text = card.dataset.endVerb + ' ' + fmt(end - now); }
                        else { state = 'open'; badge = 'LIVE'; text = card.dataset.openText; }
                    } else if (completed || (end > 0 && end <= now)) {
                        state = 'closed'; badge = 'ENDED'; text = card.dataset.closedText;
                    } else if (start > now) {
                        state = 'upcoming'; badge = 'UPCOMING'; text = card.dataset.startVerb + ' ' + fmt(start - now);
                    } else if (start > 0 && start <= now) {
                        state = 'waiting'; badge = 'WAITING'; text = 'Start time reached — waiting to open.';
                    } else if (end > now && end > 0) {
                        state = 'upcoming'; badge = 'SCHEDULED'; text = card.dataset.endVerb + ' ' + fmt(end - now);
                    } else {
                        state = 'unscheduled'; badge = 'NO DATE'; text = 'No date is set yet.';
                    }
                    card.dataset.state = state;
                    var badgeEl = card.querySelector('[data-cd-badge]');
                    var clockEl = card.querySelector('[data-cd-clock]');
                    if (badgeEl) badgeEl.textContent = badge;
                    if (clockEl) clockEl.textContent = text;
                }
            }
            tick();
            window.setInterval(tick, 1000);
        })();
        </script>
        <?php endif; ?>
        <?php
        return (string)ob_get_clean();
    }
}
