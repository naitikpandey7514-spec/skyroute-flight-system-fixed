<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Repositories\AirportRepository;

final class AirportController
{
    private const MAX_TERM_LENGTH = 60;

    /** GET /api/airports?q=term : airport autocomplete for search forms. */
    public function index(Request $request, array $params): array
    {
        $term = trim((string) ($request->query['q'] ?? ''));
        if (mb_strlen($term) > self::MAX_TERM_LENGTH) {
            throw new HttpException(422, 'validation_failed', 'Search term is too long.');
        }
        // Permit letters, digits, spaces, hyphens, apostrophes, and parentheses only.
        if ($term !== '' && preg_match('/^[\p{L}\p{N} .\'()\-]+$/u', $term) !== 1) {
            throw new HttpException(422, 'validation_failed', 'Search term contains unsupported characters.');
        }

        return (new AirportRepository())->search($term, 50);
    }

    /** GET /api/airports/{id} */
    public function show(Request $request, array $params): array
    {
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Airport id must be a positive integer.');
        }
        $airport = (new AirportRepository())->findById((int) $id);
        if ($airport === null) {
            throw new HttpException(404, 'not_found', 'Airport not found.');
        }
        return $airport;
    }
}
