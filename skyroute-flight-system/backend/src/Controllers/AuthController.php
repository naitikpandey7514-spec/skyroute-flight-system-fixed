<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use DateTimeImmutable;
use SkyRoute\Core\Config;
use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\PasswordPolicy;

final class AuthController
{
    private AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService();
    }

    /** GET /api/auth/me : current user and CSRF token, or 401 when logged out. */
    public function me(Request $request, array $params): array
    {
        $context = $this->auth->requireUser($request, verifyCsrf: false);
        return ['user' => $context['user'], 'csrf_token' => $context['csrf_token']];
    }

    /** POST /api/auth/register */
    public function register(Request $request, array $params): never
    {
        $v = new Validator($request->json());
        $fullName = $v->text('full_name', 2, 120);
        $v->pattern('full_name', $fullName, "/^[\\p{L} .'\\-]+$/u", 'Name may contain letters, spaces, dots, apostrophes, and hyphens only.');
        $email = $v->email('email');
        $mobile = preg_replace('/[\s\-]/', '', $v->text('mobile', 10, 20));
        $v->pattern('mobile', $mobile, '/^\+?[0-9]{10,15}$/', 'Enter a valid mobile number with 10 to 15 digits.');
        $dob = $v->date('date_of_birth');
        $password = $v->raw('password');
        $confirm = $v->raw('confirm_password');
        $address = $v->text('address_line', 0, 200, required: false);
        $nationality = $v->text('nationality', 0, 100, required: false);
        if (!$v->bool('accept_terms')) {
            $v->fail('accept_terms', 'You must accept the terms and conditions.');
        }

        if ($dob !== null) {
            $dobDate = new DateTimeImmutable($dob);
            $age = $dobDate->diff(new DateTimeImmutable('today'))->y;
            if ($dobDate > new DateTimeImmutable('today') || $age > 120) {
                $v->fail('date_of_birth', 'Enter a valid date of birth.');
            } elseif ($age < Config::get('auth.min_account_age', 18)) {
                $v->fail('date_of_birth', 'You must be at least 18 years old to create an account.');
            }
        }

        foreach (PasswordPolicy::errors($password, $email) as $message) {
            $v->fail('password', $message);
        }
        if ($password !== $confirm) {
            $v->fail('confirm_password', 'Passwords do not match.');
        }
        $v->validate();

        $result = $this->auth->register([
            'full_name' => $fullName,
            'email' => $email,
            'mobile' => $mobile,
            'date_of_birth' => $dob,
            'password' => $password,
            'address_line' => $address !== '' ? $address : null,
            'nationality' => $nationality !== '' ? $nationality : null,
        ], $request);

        Response::json($result, 201);
    }

    /** POST /api/auth/login */
    public function login(Request $request, array $params): array
    {
        $v = new Validator($request->json());
        $email = $v->email('email');
        $password = $v->raw('password');
        if ($password === '') {
            $v->fail('password', 'Password is required.');
        }
        $v->validate();

        return $this->auth->login($email, $password, $request);
    }

    /** POST /api/auth/logout (requires CSRF) */
    public function logout(Request $request, array $params): array
    {
        $context = $this->auth->authenticate($request);
        if ($context !== null && $request->header('x-csrf-token') !== $context['csrf_token']) {
            throw new HttpException(403, 'csrf_failed', 'Your session could not be verified. Refresh the page and try again.');
        }
        $this->auth->logout($request, $context);
        return ['message' => 'You have been logged out.'];
    }

    /** POST /api/auth/forgot-password */
    public function forgotPassword(Request $request, array $params): array
    {
        $v = new Validator($request->json());
        $email = $v->email('email');
        $v->validate();

        $this->auth->requestPasswordReset($email, $request);
        return ['message' => 'If an account exists for this email, a reset link has been sent.'];
    }

    /** POST /api/auth/reset-password */
    public function resetPassword(Request $request, array $params): array
    {
        $v = new Validator($request->json());
        $token = trim($v->raw('token'));
        $password = $v->raw('password');
        $confirm = $v->raw('confirm_password');
        if ($token === '') {
            $v->fail('token', 'Reset token is required.');
        }
        foreach (PasswordPolicy::errors($password) as $message) {
            $v->fail('password', $message);
        }
        if ($password !== $confirm) {
            $v->fail('confirm_password', 'Passwords do not match.');
        }
        $v->validate();

        $this->auth->resetPassword($token, $password, $request);
        return ['message' => 'Your password has been reset. Please log in with your new password.'];
    }
}
