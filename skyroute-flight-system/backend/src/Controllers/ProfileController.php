<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use DateTimeImmutable;
use SkyRoute\Core\Config;
use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Repositories\SavedPassengerRepository;
use SkyRoute\Repositories\UserRepository;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\PasswordPolicy;

final class ProfileController
{
    private const CABINS = ['economy', 'premium_economy', 'business', 'first'];
    private const SEATS = ['window', 'aisle', 'middle', 'any'];
    private const GENDERS = ['female', 'male', 'other', 'prefer_not_to_say'];
    private const RELATIONS = ['self', 'family', 'friend', 'other'];

    private AuthService $auth;
    private UserRepository $users;
    private SavedPassengerRepository $passengers;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->users = new UserRepository();
        $this->passengers = new SavedPassengerRepository();
    }

    /** GET /api/profile */
    public function show(Request $request, array $params): array
    {
        $context = $this->auth->requireUser($request, verifyCsrf: false);
        return $this->profileResponse((int) $context['user']['id']);
    }

    /** PUT /api/profile : contact details and preferences. Email and date of birth are not editable here. */
    public function update(Request $request, array $params): array
    {
        $context = $this->auth->requireUser($request);
        $userId = (int) $context['user']['id'];
        $v = new Validator($request->json());

        $fullName = $v->text('full_name', 2, 120);
        $v->pattern('full_name', $fullName, "/^[\\p{L} .'\\-]+$/u", 'Name may contain letters, spaces, dots, apostrophes, and hyphens only.');
        $mobile = preg_replace('/[\s\-]/', '', $v->text('mobile', 10, 20));
        $v->pattern('mobile', $mobile, '/^\+?[0-9]{10,15}$/', 'Enter a valid mobile number with 10 to 15 digits.');
        $current = $this->users->getProfile($userId);
        $profile = [
            'address_line' => $this->optional($v, 'address_line', 200),
            'city' => $this->optional($v, 'city', 100),
            'state' => $this->optional($v, 'state', 100),
            'postal_code' => $this->optional($v, 'postal_code', 12),
            'country' => $this->optional($v, 'country', 100) ?? 'India',
            'nationality' => $this->optional($v, 'nationality', 100),
            'preferred_cabin' => $v->choice('preferred_cabin', self::CABINS, 'economy'),
            'preferred_seat' => $v->choice('preferred_seat', self::SEATS, 'any'),
            'newsletter_opt_in' => $v->bool('newsletter_opt_in'),
        ];
        $v->validate();

        $this->users->updateContact($userId, $fullName, $mobile);
        $this->users->saveProfile($userId, $profile);
        return $this->profileResponse($userId);
    }

    /** POST /api/profile/password */
    public function changePassword(Request $request, array $params): array
    {
        $context = $this->auth->requireUser($request);
        $v = new Validator($request->json());
        $current = $v->raw('current_password');
        $new = $v->raw('new_password');
        $confirm = $v->raw('confirm_password');
        if ($current === '') {
            $v->fail('current_password', 'Current password is required.');
        }
        foreach (PasswordPolicy::errors($new, (string) $context['user']['email']) as $message) {
            $v->fail('new_password', $message);
        }
        if ($new !== $confirm) {
            $v->fail('confirm_password', 'Passwords do not match.');
        }
        if ($current !== '' && $current === $new) {
            $v->fail('new_password', 'New password must be different from the current password.');
        }
        $v->validate();

        $this->auth->changePassword($context, $current, $new, $request);
        return ['message' => 'Password updated. You were signed out of other devices.'];
    }

    /** GET /api/profile/passengers */
    public function listPassengers(Request $request, array $params): array
    {
        $context = $this->auth->requireUser($request, verifyCsrf: false);
        return $this->passengers->listForUser((int) $context['user']['id']);
    }

    /** POST /api/profile/passengers */
    public function storePassenger(Request $request, array $params): never
    {
        $context = $this->auth->requireUser($request);
        $userId = (int) $context['user']['id'];
        $v = new Validator($request->json());

        $name = $v->text('full_name', 2, 120);
        $v->pattern('full_name', $name, "/^[\\p{L} .'\\-]+$/u", 'Name may contain letters, spaces, dots, apostrophes, and hyphens only.');
        $dob = $v->date('date_of_birth');
        if ($dob !== null && new DateTimeImmutable($dob) > new DateTimeImmutable('today')) {
            $v->fail('date_of_birth', 'Date of birth cannot be in the future.');
        }
        $gender = $v->choice('gender', self::GENDERS);
        $nationality = $this->optional($v, 'nationality', 100);
        $relation = $v->choice('relation_type', self::RELATIONS, 'other');
        $v->validate();

        if ($this->passengers->countForUser($userId) >= (int) Config::get('auth.max_saved_passengers', 9)) {
            throw new HttpException(422, 'limit_reached', 'You can save up to 9 passengers.');
        }

        $saved = $this->passengers->create($userId, [
            'full_name' => $name,
            'date_of_birth' => $dob,
            'gender' => $gender,
            'nationality' => $nationality,
            'relation_type' => $relation,
        ]);
        Response::json($saved, 201);
    }

    /** DELETE /api/profile/passengers/{id} */
    public function deletePassenger(Request $request, array $params): array
    {
        $context = $this->auth->requireUser($request);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Passenger id must be a positive integer.');
        }
        if (!$this->passengers->delete((int) $context['user']['id'], (int) $id)) {
            throw new HttpException(404, 'not_found', 'Saved passenger not found.');
        }
        return ['message' => 'Saved passenger removed.'];
    }

    private function profileResponse(int $userId): array
    {
        $user = $this->users->findById($userId);
        return [
            'user' => AuthService::publicUser($user),
            'profile' => $this->users->getProfile($userId),
        ];
    }

    private function optional(Validator $v, string $field, int $max): ?string
    {
        $value = $v->text($field, 0, $max, required: false);
        return $value === '' ? null : $value;
    }
}
