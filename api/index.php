<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Game.php';
require_once __DIR__ . '/../app/Auth.php';

$path = trim((string)($_GET['r'] ?? ''), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = json_decode((string)file_get_contents('php://input'), true) ?? [];

function json_out(mixed $data, int $code = 200): void
{
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function auth_pair(array $in): array
{
    $pid = (int)($in['player_id'] ?? 0);
    $secret = (string)($in['secret'] ?? '');
    if ($pid <= 0 || $secret === '') {
        json_out(['error' => 'Нет сессии игрока'], 401);
    }
    return [$pid, $secret];
}

try {
    $auth = new Auth();

    // VK OAuth: редиректы (не JSON).
    if ($method === 'GET' && $path === 'auth/vk/start') {
        $auth->vkStartRedirect();
    }
    if ($method === 'GET' && $path === 'auth/vk/callback') {
        $auth->vkCallback(
            isset($_GET['code']) ? (string)$_GET['code'] : null,
            isset($_GET['state']) ? (string)$_GET['state'] : null,
            isset($_GET['error']) ? (string)$_GET['error'] : null
        );
    }

    header('Content-Type: application/json; charset=utf-8');

    if ($method === 'GET' && $path === 'auth/me') {
        json_out($auth->me());
    }
    if ($method === 'POST' && $path === 'auth/register') {
        json_out($auth->register(
            (string)($input['email'] ?? ''),
            (string)($input['password'] ?? ''),
            (string)($input['name'] ?? '')
        ));
    }
    if ($method === 'POST' && $path === 'auth/login') {
        json_out($auth->login(
            (string)($input['email'] ?? ''),
            (string)($input['password'] ?? '')
        ));
    }
    if ($method === 'POST' && $path === 'auth/logout') {
        json_out($auth->logout());
    }

    $g = new Game();
    $account = $auth->user();
    $accountId = $account ? (int)$account['id'] : null;
    $accountName = $account ? (string)$account['display_name'] : '';

    if ($method === 'POST' && $path === 'session/create') {
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '' && $accountName !== '') {
            $name = $accountName;
        }
        json_out($g->create(
            $name,
            (string)($input['drink_tag'] ?? 'steklyshki'),
            (string)($input['pack_id'] ?? 'ink-yard'),
            $accountId
        ));
    }
    if ($method === 'POST' && $path === 'session/join') {
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '' && $accountName !== '') {
            $name = $accountName;
        }
        json_out($g->join(
            (string)($input['code'] ?? ''),
            $name,
            (string)($input['drink_tag'] ?? 'steklyshki'),
            $accountId
        ));
    }
    if ($method === 'POST' && $path === 'player/drink') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->setDrink($pid, $secret, (string)($input['drink_tag'] ?? 'steklyshki')));
    }
    if ($method === 'POST' && $path === 'session/bots') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->fillBots($pid, $secret));
    }
    if ($method === 'POST' && $path === 'session/table-size') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->setTableSize($pid, $secret, (int)($input['size'] ?? 6)));
    }
    if ($method === 'POST' && $path === 'session/bots-auto') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->setBotsAuto($pid, $secret, !empty($input['on'])));
    }
    if ($method === 'POST' && $path === 'session/bots-tick') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->tickBots($pid, $secret));
    }
    if ($method === 'POST' && $path === 'session/rewind') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->rewindRound($pid, $secret));
    }
    if ($method === 'POST' && $path === 'session/reseat') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->reseatTable($pid, $secret));
    }
    if ($method === 'POST' && $path === 'session/start') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->start($pid, $secret));
    }
    if ($method === 'POST' && $path === 'session/end') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->hostEnd($pid, $secret));
    }
    if ($method === 'POST' && $path === 'round/extend') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->extendPhase($pid, $secret, (int)($input['seconds'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'session/communique') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->communiqueFor($pid, $secret));
    }
    if ($method === 'POST' && $path === 'round/lay') {
        [$pid, $secret] = auth_pair($input);
        $card = array_key_exists('card_id', $input) && $input['card_id'] !== null && $input['card_id'] !== ''
            ? (int)$input['card_id']
            : null;
        json_out($g->lay($pid, $secret, $card));
    }
    if ($method === 'POST' && $path === 'round/bet') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->bet($pid, $secret, (int)($input['slot'] ?? 0), (int)($input['amount'] ?? 1)));
    }
    if ($method === 'POST' && $path === 'round/bet-cancel') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->cancelBet($pid, $secret));
    }
    if ($method === 'POST' && $path === 'round/pass') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->passBet($pid, $secret));
    }
    if ($method === 'POST' && $path === 'round/ready') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->ready($pid, $secret));
    }
    if ($method === 'POST' && $path === 'round/settle-ack') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->ackSettle($pid, $secret, (string)($input['choice'] ?? 'like')));
    }
    if ($method === 'POST' && $path === 'wallet/loan') {
        [$pid, $secret] = auth_pair($input);
        $amount = array_key_exists('amount', $input) ? (int)$input['amount'] : null;
        json_out($g->loan($pid, $secret, $amount));
    }
    if ($method === 'POST' && $path === 'wallet/voucher') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->buyVoucher($pid, $secret));
    }
    if ($method === 'POST' && $path === 'wallet/redeem') {
        [$pid, $secret] = auth_pair($input);
        $voucherId = isset($input['voucher_id']) ? (int)$input['voucher_id'] : null;
        json_out($g->redeem($pid, $secret, $voucherId));
    }
    if ($method === 'POST' && $path === 'wallet/voucher-sell') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->sellVoucher($pid, $secret));
    }
    if ($method === 'POST' && $path === 'deal/voucher-list') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->listVoucherAuction($pid, $secret));
    }
    if ($method === 'POST' && $path === 'deal/voucher-buy') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->buyVoucherAuction($pid, $secret, (int)($input['lot_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'wallet/card-bank') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->buyBankCard($pid, $secret));
    }
    if ($method === 'POST' && $path === 'wallet/deposit') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->deposit($pid, $secret));
    }
    if ($method === 'POST' && $path === 'deal/card') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->sellCard($pid, $secret, (int)($input['to_player_id'] ?? 0), (int)($input['card_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'deal/auction-list') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->listAuction($pid, $secret, (int)($input['card_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'deal/auction-request') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->requestMateAuction($pid, $secret, (int)($input['mate_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'deal/auction-buy') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->buyAuction($pid, $secret, (int)($input['lot_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'deal/auction-cancel') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->cancelAuction($pid, $secret, (int)($input['lot_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'deal/voucher-cancel') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->cancelVoucherAuction($pid, $secret, (int)($input['lot_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'wallet/p2p') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->p2pLoan($pid, $secret, (int)($input['to_player_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'wallet/p2p-repay') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->p2pRepay($pid, $secret, (int)($input['lender_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'team/create') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->createTeam($pid, $secret, (string)($input['name'] ?? 'Команда')));
    }
    if ($method === 'POST' && $path === 'team/invite') {
        [$pid, $secret] = auth_pair($input);
        $replace = array_key_exists('replace_player_id', $input) ? (int)$input['replace_player_id'] : null;
        json_out($g->inviteTeam($pid, $secret, (int)($input['to_player_id'] ?? 0), $replace));
    }
    if ($method === 'POST' && $path === 'team/kick') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->kickTeamMember($pid, $secret, (int)($input['member_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'team/finalize') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->finalizeTeam($pid, $secret));
    }
    if ($method === 'POST' && $path === 'team/accept') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->acceptTeam($pid, $secret, (int)($input['team_id'] ?? 0)));
    }
    if ($method === 'POST' && $path === 'team/decline') {
        [$pid, $secret] = auth_pair($input);
        json_out($g->declineTeam($pid, $secret, (int)($input['team_id'] ?? 0)));
    }
    if ($method === 'GET' && $path === 'state') {
        $pid = (int)($_GET['player_id'] ?? 0);
        $secret = (string)($_GET['secret'] ?? '');
        json_out($g->stateFor($pid, $secret));
    }
    if ($method === 'GET' && $path === 'bots/rating') {
        $castOnly = !isset($_GET['all']) || $_GET['all'] === '' || $_GET['all'] === '0';
        $scope = (isset($_GET['scope']) && $_GET['scope'] === 'career') ? 'career' : 'batch';
        json_out(BotStats::ratingPayload(Db::pdo(), $castOnly, $scope));
    }
    json_out(['error' => 'Неизвестный запрос'], 404);
} catch (Throwable $e) {
    json_out(['error' => $e->getMessage()], 400);
}
