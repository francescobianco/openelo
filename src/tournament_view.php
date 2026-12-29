<?php
/**
 * Tournament Platform - Small view helpers shared by the tournament pages.
 */

require_once __DIR__ . '/tournament.php';

function tournamentStatusBadge(string $status): string {
    $class = [
        'registration' => 'badge-pending',
        'running'      => 'badge-success',
        'finished'     => 'badge-warning',
    ][$status] ?? 'badge-pending';
    return '<span class="badge ' . $class . '">' . htmlspecialchars(tournamentStatusLabel($status)) . '</span>';
}

/**
 * A tournament card for grids (dashboard, my tournaments, public listing).
 * $manage = true links to the organizer area, otherwise to the public page.
 *
 * Layout: status + system pill, title, organizer (public), a small grid of
 * facts with icons, and a footer that changes with the status (start date,
 * round progress, finished).
 */
function tournamentCard(array $t, bool $manage = false): string {
    $id      = (int)$t['id'];
    $href    = $manage ? "?page=tournament_manage&id={$id}" : "?page=tournament&id={$id}";
    $players = (int)($t['player_count'] ?? 0);
    $total   = tournamentTotalRounds($t, $players);
    $current = (int)($t['current_round'] ?? 0);
    $modes   = tournamentModes();
    $system  = $t['system'];
    $where   = ($modes[$t['mode']] ?? $t['mode']) . (!empty($t['online_platform']) ? ' · ' . $t['online_platform'] : '');
    $organizer = !$manage && !empty($t['organizer_first_name'])
        ? trim(($t['organizer_school'] ?: '') ?: ($t['organizer_first_name'] . ' ' . $t['organizer_last_name']))
        : null;

    ob_start(); ?>
    <a href="<?= $href ?>" class="circuit-card-link">
        <div class="circuit-card tour-card tour-card-<?= htmlspecialchars($t['status']) ?>">
            <div class="tc-top">
                <span class="tc-system tc-system-<?= htmlspecialchars($system) ?>"><?= htmlspecialchars(__('tour_system_short_' . $system)) ?></span>
                <span class="tc-badges">
                    <?php if (($t['role'] ?? '') === 'admin'): ?><span class="badge badge-pending"><?= __('tadm_role_admin') ?></span><?php endif; ?>
                    <?= tournamentStatusBadge($t['status']) ?>
                </span>
            </div>

            <h3 class="tc-title"><?= htmlspecialchars($t['name']) ?></h3>
            <?php if ($organizer): ?>
            <div class="tc-org"><?= __('tour_organized_by') ?> <strong><?= htmlspecialchars($organizer) ?></strong></div>
            <?php endif; ?>

            <ul class="tc-facts">
                <li><span class="tc-ico" aria-hidden="true">👥</span><span><strong><?= $players ?></strong> <?= mb_strtolower(__('tour_tab_players')) ?></span></li>
                <li><span class="tc-ico" aria-hidden="true">🗓</span><span><?= sprintf(__('tour_card_round_every'), (int)$t['round_days']) ?></span></li>
                <li><span class="tc-ico" aria-hidden="true">📍</span><span><?= htmlspecialchars($where) ?></span></li>
                <?php if (!empty($t['time_control'])): ?>
                <li><span class="tc-ico" aria-hidden="true">⏱</span><span><?= htmlspecialchars($t['time_control']) ?></span></li>
                <?php endif; ?>
                <?php if ($system === 'dynamic'): ?>
                <li><span class="tc-ico" aria-hidden="true">🏅</span><span><?= sprintf(__('tour_best_n_title'), (int)($t['counted_results'] ?? 4)) ?></span></li>
                <?php elseif ($total > 0): ?>
                <li><span class="tc-ico" aria-hidden="true">🔢</span><span><?= sprintf(__('tour_card_rounds_total'), $total) ?></span></li>
                <?php endif; ?>
            </ul>

            <div class="tc-foot">
                <?php if ($t['status'] === 'registration'): ?>
                    <span class="tc-foot-label"><?= !empty($t['start_date']) ? __('tour_card_starts') : __('tour_card_not_started') ?></span>
                    <?php if (!empty($t['start_date'])): ?><strong><?= tournamentDate($t['start_date']) ?></strong><?php endif; ?>
                <?php elseif ($t['status'] === 'finished'): ?>
                    <span class="tc-foot-label">🏆 <?= __('tour_status_finished') ?></span>
                    <strong><?= $current ?> <?= mb_strtolower(__('tour_tab_rounds')) ?></strong>
                <?php else: ?>
                    <span class="tc-foot-label"><?= __('tour_round') ?> <strong><?= $current ?></strong><?= $total > 0 ? ' ' . __('tour_round_of') . ' ' . $total : '' ?></span>
                    <?php if ($total > 0): ?>
                    <div class="tour-progress tc-progress"><div class="tour-progress-bar" style="width: <?= min(100, (int)round($current / $total * 100)) ?>%"></div></div>
                    <?php else: ?>
                    <span class="tc-foot-label"><?= __('tour_entries_open') ?></span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </a>
    <?php
    return ob_get_clean();
}

/**
 * Standings table. $grid (optional) adds a column per round.
 * $absences ([playerId][round] = true) marks the rounds a player sat out.
 */
/*
 * The round-by-round matrix (one column per round) is no longer shown: to see
 * whom a player met, click the name and open their report card in the tournament.
 * $rounds / $grid / $absences are kept for compatibility but unused.
 * $playerLink: URL prefix, the player id is appended (empty = no link).
 */
function standingsTable(array $standings, array $tournament, array $rounds = [], array $grid = [], array $absences = [], string $playerLink = ''): string {
    $rounds = []; // matrix hidden (see above)
    $system    = $tournament['system'];
    $isRR      = $system === 'round_robin';
    $isDynamic = $system === 'dynamic';
    $counted   = max(1, (int)($tournament['counted_results'] ?? 4));
    $rankOf = [];
    foreach ($standings as $row) $rankOf[(int)$row['id']] = (int)$row['rank'];

    ob_start(); ?>
    <div class="table-container">
        <table class="tour-table tour-standings">
            <thead>
                <tr>
                    <th><?= __('tour_rank') ?></th>
                    <th><?= __('tour_player') ?></th>
                    <th class="num"><?= __('tour_player_rating') ?></th>
                    <?php foreach ($rounds as $r): ?>
                    <th class="num tour-round-col"><?= (int)$r['number'] ?></th>
                    <?php endforeach; ?>
                    <?php if ($isDynamic): ?>
                    <th class="num" title="<?= htmlspecialchars(sprintf(__('tour_best_n_title'), $counted)) ?>"><?= __('tour_best_col') ?></th>
                    <th class="num" title="<?= htmlspecialchars(__('tour_bu_best_title')) ?>"><?= __('tour_buchholz') ?></th>
                    <th class="num" title="<?= htmlspecialchars(__('tour_progressive_title')) ?>"><?= __('tour_progressive') ?></th>
                    <th class="num"><?= __('tour_games') ?></th>
                    <th class="num"><?= __('tour_total') ?></th>
                    <?php /* average: no longer a tie-break
                    <th class="num"><?= __('tour_average') ?></th>
                    */ ?>
                    <?php else: ?>
                    <th class="num"><?= __('tour_points') ?></th>
                    <?php if (!$isRR): ?>
                    <th class="num"><?= __('tour_buchholz_cut1') ?></th>
                    <th class="num"><?= __('tour_buchholz') ?></th>
                    <?php endif; ?>
                    <th class="num"><?= __('tour_sonneborn') ?></th>
                    <?php endif; ?>
                    <th class="num"><?= __('tour_wins') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($standings as $row):
                    $main = $isDynamic ? (float)$row['best'] : (float)$row['points']; ?>
                <tr class="<?= $row['status'] !== 'active' ? 'tour-withdrawn' : '' ?> <?= (int)$row['rank'] <= 3 && $main > 0 ? 'tour-podium tour-podium-' . (int)$row['rank'] : '' ?>">
                    <td><span class="tour-rank"><?= (int)$row['rank'] ?></span></td>
                    <td>
                        <?php if ($playerLink !== ''): ?>
                        <a href="<?= htmlspecialchars($playerLink . (int)$row['id']) ?>" class="tour-player-link"><strong><?= htmlspecialchars(playerName($row)) ?></strong></a>
                        <?php else: ?>
                        <strong><?= htmlspecialchars(playerName($row)) ?></strong>
                        <?php endif; ?>
                        <?php if (!empty($row['club'])): ?><small class="tour-muted"> · <?= htmlspecialchars($row['club']) ?></small><?php endif; ?>
                        <?php if ($row['status'] !== 'active'): ?><small class="tour-muted"> (<?= __('tour_withdrawn') ?>)</small><?php endif; ?>
                    </td>
                    <td class="num"><?= $row['rating'] ? (int)$row['rating'] : '' ?></td>
                    <?php foreach ($rounds as $r):
                        $cells = $grid[(int)$row['id']][(int)$r['number']] ?? []; ?>
                    <td class="num tour-round-col">
                        <?php if (empty($cells)): ?>
                            <?php if (!empty($absences[(int)$row['id']][(int)$r['number']])): ?>
                            <span class="tour-cell tour-absent" title="<?= __('tour_absent') ?>"><?= __('tour_absent_short') ?></span>
                            <?php else: ?>
                            <span class="tour-muted">–</span>
                            <?php endif; ?>
                        <?php else: foreach ($cells as $i => $cell): ?>
                            <?= $i > 0 ? '<br>' : '' ?>
                            <?php if ($cell['opp'] === null): ?>
                            <span class="tour-cell" title="<?= __('tour_bye') ?>">+</span>
                            <?php else: ?>
                            <span class="tour-cell tour-cell-<?= $cell['colour'] === 'W' ? 'w' : 'b' ?>"><?= $rankOf[$cell['opp']] ?? '?' ?><?= $cell['score'] === null ? '' : ($cell['score'] == 1 ? '+' : ($cell['score'] == 0.5 ? '=' : '-')) ?></span>
                            <?php endif; ?>
                        <?php endforeach; endif; ?>
                    </td>
                    <?php endforeach; ?>
                    <?php if ($isDynamic): ?>
                    <td class="num"><strong class="tour-points"><?= formatPoints((float)$row['best']) ?></strong></td>
                    <td class="num"><?= formatPoints((float)$row['bu_best']) ?></td>
                    <td class="num"><?= formatPoints((float)$row['progressive']) ?></td>
                    <td class="num"><?= count($row['scores']) ?></td>
                    <td class="num"><?= formatPoints((float)$row['points']) ?></td>
                    <?php /* average: no longer a tie-break
                    <td class="num"><?= count($row['scores']) ? rtrim(rtrim(number_format((float)$row['average'], 2, ',', ''), '0'), ',') : '' ?></td>
                    */ ?>
                    <?php else: ?>
                    <td class="num"><strong class="tour-points"><?= formatPoints((float)$row['points']) ?></strong></td>
                    <?php if (!$isRR): ?>
                    <td class="num"><?= formatPoints((float)$row['buchholz_cut1']) ?></td>
                    <td class="num"><?= formatPoints((float)$row['buchholz']) ?></td>
                    <?php endif; ?>
                    <td class="num"><?= rtrim(rtrim(number_format((float)$row['sonneborn'], 2, ',', ''), '0'), ',') ?></td>
                    <?php endif; ?>
                    <td class="num"><?= (int)$row['wins'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="tour-muted tour-note"><?= $isDynamic ? sprintf(__('tour_tiebreak_note_dynamic'), $counted) : __('tour_tiebreak_note_' . ($isRR ? 'round_robin' : 'swiss')) ?></p>
    <?php
    return ob_get_clean();
}

/**
 * Players with two games in the same round (triangle), as a set of ids.
 */
function doubleRoundPlayers(array $pairings): array {
    $count = [];
    foreach ($pairings as $g) {
        foreach (['white_player_id', 'black_player_id'] as $col) {
            if ($g[$col] !== null) $count[(int)$g[$col]] = ($count[(int)$g[$col]] ?? 0) + 1;
        }
    }
    return array_fill_keys(array_keys(array_filter($count, fn($n) => $n > 1)), true);
}

/**
 * Pairing row cells (white / black names) shared by public and manage pages.
 */
function pairingPlayerCell(array $g, string $side): string {
    $first = $g[$side . '_first_name'] ?? null;
    if ($first === null) {
        return '<span class="tour-muted">' . __('tour_bye') . '</span>';
    }
    $html = '<span class="tour-piece tour-piece-' . ($side === 'white' ? 'w' : 'b') . '"></span>'
          . htmlspecialchars(trim($g[$side . '_last_name'] . ' ' . $first));
    if (!empty($g[$side . '_rating'])) {
        $html .= ' <small class="tour-muted">' . (int)$g[$side . '_rating'] . '</small>';
    }
    if (!empty($g[$side . '_handle'])) {
        $html .= '<br><small class="tour-muted">@' . htmlspecialchars($g[$side . '_handle']) . '</small>';
    }
    return $html;
}

/**
 * Default values of the tournament form.
 */
function tournamentFormDefaults(): array {
    return [
        'name' => '', 'description' => '', 'location' => '', 'mode' => 'hybrid',
        'online_platform' => '', 'system' => 'dynamic', 'rounds_planned' => '5',
        'round_days' => '30', 'counted_results' => '4', 'time_control' => '', 'start_date' => '', 'is_public' => '1',
    ];
}

/**
 * Validate and normalize posted tournament fields.
 */
function tournamentFormFromPost(array $post): array {
    $form = tournamentFormDefaults();
    foreach ($form as $key => $_) {
        $form[$key] = trim((string)($post[$key] ?? ''));
    }
    $form['is_public'] = !empty($post['is_public']) ? '1' : '0';
    if ($form['name'] === '') {
        throw new Exception(__('error_required'));
    }
    if (!array_key_exists($form['system'], tournamentSystems())) $form['system'] = 'dynamic';
    if (!array_key_exists($form['mode'], tournamentModes()))     $form['mode'] = 'offline';
    $form['rounds_planned'] = (string)max(1, min(30, (int)$form['rounds_planned'] ?: 5));
    $form['round_days']     = (string)max(1, min(60, (int)$form['round_days'] ?: 30));
    $form['counted_results'] = (string)max(1, min(30, (int)$form['counted_results'] ?: 4));
    return $form;
}

/**
 * Tournament fields (create + settings). $lockSystem once rounds exist.
 */
function tournamentFormFields(array $form, bool $lockSystem = false): string {
    ob_start(); ?>
    <div class="form-group">
        <label for="name"><?= __('tour_name') ?> *</label>
        <input type="text" id="name" name="name" required maxlength="190" value="<?= htmlspecialchars($form['name']) ?>"
               placeholder="<?= getCurrentLang() === 'it' ? 'Torneo d\'inverno 2027' : 'Winter tournament 2027' ?>">
    </div>

    <div class="form-row">
        <div class="form-group">
            <label for="system"><?= __('tour_system') ?></label>
            <select id="system" name="system" <?= $lockSystem ? 'disabled' : '' ?>>
                <?php foreach (tournamentSystems() as $value => $label): ?>
                <option value="<?= $value ?>" <?= $form['system'] === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($lockSystem): ?><input type="hidden" name="system" value="<?= htmlspecialchars($form['system']) ?>"><?php endif; ?>
            <small class="tour-muted" data-system-only="dynamic"><?= __('tour_dynamic_hint') ?></small>
            <small class="tour-muted" data-system-only="round_robin"><?= __('tour_rounds_rr_hint') ?></small>
        </div>
        <div class="form-group" data-system-only="swiss">
            <label for="rounds_planned"><?= __('tour_rounds_planned') ?></label>
            <input type="number" id="rounds_planned" name="rounds_planned" min="1" max="30" value="<?= htmlspecialchars($form['rounds_planned']) ?>">
        </div>
        <div class="form-group" data-system-only="dynamic">
            <label for="counted_results"><?= __('tour_counted_results') ?></label>
            <input type="number" id="counted_results" name="counted_results" min="1" max="30" value="<?= htmlspecialchars($form['counted_results']) ?>">
            <small class="tour-muted"><?= __('tour_counted_results_hint') ?></small>
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label for="round_days"><?= __('tour_round_days') ?></label>
            <input type="number" id="round_days" name="round_days" min="1" max="60" value="<?= htmlspecialchars($form['round_days']) ?>">
            <small class="tour-muted"><?= __('tour_round_days_hint') ?></small>
        </div>
        <div class="form-group">
            <label for="start_date"><?= __('tour_start_date') ?> <small>(<?= __('common_optional') ?>)</small></label>
            <input type="date" id="start_date" name="start_date" value="<?= htmlspecialchars($form['start_date']) ?>">
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label for="mode"><?= __('tour_mode') ?></label>
            <select id="mode" name="mode">
                <?php foreach (tournamentModes() as $value => $label): ?>
                <option value="<?= $value ?>" <?= $form['mode'] === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="online_platform"><?= __('tour_online_platform') ?> <small>(<?= __('common_optional') ?>)</small></label>
            <input type="text" id="online_platform" name="online_platform" maxlength="190" value="<?= htmlspecialchars($form['online_platform']) ?>"
                   placeholder="<?= htmlspecialchars(__('tour_online_platform_hint')) ?>">
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label for="location"><?= __('tour_location') ?> <small>(<?= __('common_optional') ?>)</small></label>
            <input type="text" id="location" name="location" maxlength="190" value="<?= htmlspecialchars($form['location']) ?>">
        </div>
        <div class="form-group">
            <label for="time_control"><?= __('tour_time_control') ?> <small>(<?= __('common_optional') ?>)</small></label>
            <input type="text" id="time_control" name="time_control" maxlength="100" placeholder="60' + 30''" value="<?= htmlspecialchars($form['time_control']) ?>">
        </div>
    </div>

    <div class="form-group">
        <label for="description"><?= __('tour_description') ?> <small>(<?= __('common_optional') ?>)</small></label>
        <textarea id="description" name="description" rows="4"><?= htmlspecialchars($form['description']) ?></textarea>
    </div>

    <div class="form-group">
        <label class="tour-check">
            <input type="checkbox" name="is_public" value="1" <?= $form['is_public'] === '1' ? 'checked' : '' ?>>
            <?= __('tour_is_public') ?>
        </label>
    </div>
    <script>
    (function () {
        var sel = document.getElementById('system');
        if (!sel) return;
        function sync() {
            document.querySelectorAll('[data-system-only]').forEach(function (el) {
                el.style.display = el.getAttribute('data-system-only') === sel.value ? '' : 'none';
            });
        }
        sel.addEventListener('change', sync);
        sync();
    })();
    </script>
    <?php
    return ob_get_clean();
}
