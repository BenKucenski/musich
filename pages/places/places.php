<?php
declare(strict_types=1);

namespace pages\places;

use InvalidArgumentException;
use Musich\CurrentUser;
use Musich\LibraryCatalog;
use Musich\Page;

/** Saves where a playlist was left, so any of the account's devices picks it up there. */
final class places extends Page
{
    public static function Post(): void
    {
        $account = CurrentUser::account();
        if ($account->MustChangePassword) {
            http_response_code(403);
            exit;
        }
        header('Content-Type: application/json');
        $id = $_POST['id'] ?? null;
        $place = $_POST['place'] ?? null;
        try {
            if (!is_string($id) || !preg_match('/\A[0-9a-f]{16}\z/', $id) || ($place !== null && !is_array($place))) {
                throw new InvalidArgumentException('That place could not be saved.');
            }
            LibraryCatalog::savePlace($account->Email, $id, $place);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['error' => $e->getMessage()]);
            exit;
        }
        echo json_encode(['saved' => true]);
        exit;
    }
}
