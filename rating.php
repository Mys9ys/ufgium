<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Db.php';
require_once __DIR__ . '/app/Bots.php';
require_once __DIR__ . '/app/BotStats.php';

$db = Db::pdo();
$castOnly = !isset($_GET['all']) || $_GET['all'] === '' || $_GET['all'] === '0';
$hasBatch = BotStats::latestBatch() !== null;
$scope = (isset($_GET['scope']) && $_GET['scope'] === 'career')
    ? 'career'
    : ($hasBatch ? 'batch' : 'career');
$data = BotStats::ratingPayload($db, $castOnly, $scope);
$board = $data['leaderboard'];
$meta = $data['meta'];
$batch = $data['batch'] ?? null;

$q = static function (array $extra = []) use ($castOnly, $scope): string {
    $p = [
        'scope' => (string)($extra['scope'] ?? $scope),
    ];
    $wantAll = array_key_exists('all', $extra) ? (bool)$extra['all'] : !$castOnly;
    if ($wantAll) {
        $p['all'] = '1';
    }
    return '/rating.php?' . http_build_query($p);
};

$esc = static fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$talentClass = static function (string $t): string {
    return match ($t) {
        'captain' => 'talent-captain',
        'crew' => 'talent-crew',
        'broker' => 'talent-broker',
        'cautious' => 'talent-cautious',
        'grinder' => 'talent-grinder',
        default => '',
    };
};
?>
<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Рейтинг ботов — UFGium</title>
  <link rel="icon" href="/assets/favicon.png" type="image/png" sizes="32x32">
  <link rel="stylesheet" href="/assets/app.css?v=rating3">
  <script>
    try { if (localStorage.getItem('ufgium-theme') === 'light') document.documentElement.classList.add('light'); } catch (e) {}
  </script>
</head>
<body>
  <div class="stage stage-rating">
    <header>
      <button type="button" class="theme" id="theme" aria-label="Светлая или тёмная тема">
        <span class="sun" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4" fill="currentColor" stroke="none"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/></svg></span>
        <span class="moon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M15 3a9 9 0 1 0 6 14A7 7 0 0 1 15 3z"/></svg></span>
        <i class="knob"></i>
      </button>
      <h1>UFGIUM</h1>
      <p>Рейтинг ботов · по сумме трат</p>
    </header>
    <div class="wrap">
      <section class="card rating-card">
        <div class="rating-nav">
          <a href="/">← К столу</a>
          <?php if ($castOnly): ?>
            <a href="<?= $esc($q(['all' => true])) ?>">Все посадки</a>
          <?php else: ?>
            <a href="<?= $esc($q(['all' => false])) ?>">Только каст</a>
          <?php endif; ?>
        </div>

        <?php if ($hasBatch): ?>
          <div class="rating-scope" role="tablist">
            <a class="rating-scope-btn<?= $scope === 'batch' ? ' on' : '' ?>" href="<?= $esc($q(['scope' => 'batch'])) ?>">Прогон 6/12/18/24</a>
            <a class="rating-scope-btn<?= $scope === 'career' ? ' on' : '' ?>" href="<?= $esc($q(['scope' => 'career'])) ?>">Вся карьера</a>
          </div>
        <?php endif; ?>

        <p class="muted rating-note"><?= $esc($data['note']) ?> «Ср. траты» — среднее за катку в выборке.</p>
        <?php if ($scope === 'batch' && !empty($batch['labels'])): ?>
          <p class="muted rating-meta">
            Катки: <?= $esc(implode(' · ', $batch['labels'])) ?>
          </p>
        <?php endif; ?>
        <p class="muted rating-meta">
          Сессий: <?= (int)$meta['sessions'] ?> ·
          посадок: <?= (int)$meta['seatings'] ?> ·
          в таблице: <?= count($board) ?>
          <?= $castOnly ? '· каст C50' : '· включая архив' ?>
        </p>

        <?php if ($scope === 'batch' && !empty($batch['games'])): ?>
          <div class="rating-batch-links">
            <?php foreach ($batch['games'] as $g): ?>
              <?php if (!empty($g['host_end_url'])): ?>
                <a class="ghost btn-link rating-claim" href="<?= $esc((string)$g['host_end_url']) ?>">
                  <?= $esc((string)$g['tag']) ?> · <?= $esc((string)$g['code']) ?>
                </a>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if (!$board): ?>
          <p class="muted">Пока нет данных для этой выборки.</p>
        <?php else: ?>
          <div class="rating-scroll">
            <table class="rating-table">
              <thead>
                <tr>
                  <th>#</th>
                  <th>Бот</th>
                  <th>Талант</th>
                  <th>Игр</th>
                  <th>Траты</th>
                  <th>Ср. траты</th>
                  <th>Займы</th>
                  <th>Долг</th>
                  <th>Очки</th>
                  <th>Команды</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($board as $i => $row): ?>
                <tr>
                  <td class="num"><?= $i + 1 ?></td>
                  <td class="name"><?= $esc((string)$row['name']) ?></td>
                  <td><span class="talent-pill <?= $esc($talentClass((string)$row['talent'])) ?>"><?= $esc((string)$row['talent_name']) ?></span></td>
                  <td class="num"><?= (int)$row['games_played'] ?></td>
                  <td class="num spend"><?= (int)$row['spend_total'] ?></td>
                  <td class="num"><?= $esc((string)$row['spend_avg']) ?></td>
                  <td class="num"><?= (int)$row['loaned_total'] ?></td>
                  <td class="num"><?= (int)$row['debt_total'] ?></td>
                  <td class="num"><?= (int)$row['points_total'] ?></td>
                  <td class="num"><?= (int)$row['team_games'] ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    </div>
  </div>
  <script>
    (function () {
      const btn = document.getElementById('theme');
      if (!btn) return;
      const sync = () => {
        const light = document.documentElement.classList.contains('light');
        btn.classList.toggle('light', light);
      };
      sync();
      btn.addEventListener('click', () => {
        document.documentElement.classList.toggle('light');
        try {
          localStorage.setItem('ufgium-theme', document.documentElement.classList.contains('light') ? 'light' : 'dark');
        } catch (e) {}
        sync();
      });
    })();
  </script>
</body>
</html>
