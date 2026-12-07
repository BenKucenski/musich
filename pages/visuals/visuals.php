<?php
declare(strict_types=1);

namespace pages\visuals;

use Musich\CurrentUser;
use Musich\Page;
use Musich\Visuals as Store;

/** Saves the visualization for one or more songs, for all the account's devices. */
final class visuals extends Page
{
    public static function Post(): void
    {
        $account = CurrentUser::account();
        if ($account->MustChangePassword) {
            http_response_code(403);
            exit;
        }
        $mode = self::field('mode');
        $hashes = $_POST['hashes'] ?? null;
        header('Content-Type: application/json');
        if (!is_array($hashes) || count($hashes) > 20000 || ($mode !== '' && !in_array($mode, Store::MODES, true))
            || array_filter($hashes, static fn ($hash) => !is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/', $hash))) {
            http_response_code(422);
            echo json_encode(['error' => 'That visualization could not be saved.']);
            exit;
        }
        $visuals = Store::set($account->Email, $hashes, $mode, ($_POST['saved'] ?? false) === true);
        echo json_encode(['visuals' => (object) $visuals], JSON_THROW_ON_ERROR);
        exit;
    }
}
