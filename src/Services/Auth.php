<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\BrainRegistry;
use App\Entity\User;
use App\Exception;
use App\Services\Session\SessionInterface;
use Doctrine\ORM\EntityManager;

class Auth
{
    public const string AUTHENTICATED = 'logged';

    public const string USERID = 'user_id';

    public const string USERINFO = 'user_info';

    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly Settings $settings,
        private readonly BrainRegistry $brainRegistry,
    ) {
    }

    /**
     * Checks if the current user is authenticated by verifying the presence
     * and value of the self::AUTHENTICATED session key.
     *
     * @return bool True if the user is authenticated, false otherwise.
     */
    public function isAuthenticated(SessionInterface $session): bool
    {
        return $session->has(self::AUTHENTICATED) && $session->get(self::AUTHENTICATED) === true;
    }

    /**
     * Authenticates and logs in a user by their identifier.
     *
     * Creates the user in the database if they do not exist, or updates their
     * information if they do. Persists user details from the provided info array,
     * sets user parameters in the session, initializes the brain avatar, and marks
     * the session as authenticated.
     *
     * @param string $userId The unique user identifier (OIDC sub).
     * @param array<string, mixed> $data Associative array containing user details such as firstName, lastName, email, and name.
     *
     * @throws Exception If the user cannot be found or persisted in the database.
     */
    public function login(SessionInterface $session, string $userId, array $data): void
    {
        try {
            $user = $this->findOrCreateUser($userId);
            $this->updateUserInfo($user, $data);
            $this->initializeUserSession($session, $user, $userId, $data);
        } catch (\Exception $exception) {
            throw new Exception('User [' . $userId . "] not found in database and can't add it: " . $exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * Logs out the current user by updating session data to reflect
     * that the user is no longer authenticated and clearing user information.
     */
    public function logout(SessionInterface $session): void
    {
        if ($session instanceof \App\Services\Session\HttpSession) {
            $session->destroy();
            return;
        }
        $session->clear();
    }

    public function restore(SessionInterface $session, string $userId): bool
    {
        $user = $this->entityManager->getRepository(User::class)->find($userId);
        if (! $user instanceof User) {
            return false;
        }

        $session->clear();
        $this->initializeUserSession($session, $user, $userId, [
            'firstName' => $user->getFirstName(), 'lastName' => $user->getLastName(),
            'email' => $user->getEmail(),
        ]);
        return true;
    }

    private function findOrCreateUser(string $userId): User
    {
        /** @var User|null $user */
        $user = $this->entityManager->getRepository(User::class)->find($userId);

        if ($user === null) {
            $user = new User();
            $user->setId($userId);
            $this->entityManager->persist($user);
            $this->entityManager->flush();
            $user = $this->entityManager->getRepository(User::class)->find($userId);
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function updateUserInfo(User $user, array $data): void
    {
        $user->setFirstName($data['firstName']);
        $user->setLastName($data['lastName']);
        $user->setEmail($data['email']);

        $this->entityManager->flush();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function initializeUserSession(SessionInterface $session, User $user, string $userId, array $data): void
    {
        //load user params
        foreach ($user->getParams() ?? [] as $key => $value) {
            $session->set($key, $value);
        }

        // load default params
        foreach ($this->settings->get('session.defaultParams') as $key => $value) {
            if (! $session->has($key)) {
                $session->set($key, $value);
            }
        }

        // Initialize brain avatar
        $brain = $session->get('brain_avatar');
        if ($brain === null || $brain === '' || ! $this->brainRegistry->has($brain)) {
            $session->set('brain_avatar', $this->settings->get('session.defaultParams.brain_avatar'));
        }

        // setAuthSession
        $session->set(self::AUTHENTICATED, true);
        $session->set(self::USERID, $userId);
        $session->set(self::USERINFO, [
            'firstName' => $data['firstName'],
            'lastName' => $data['lastName'],
            'email' => $data['email'],
            'displayName' => trim($data['firstName'] . ' ' . $data['lastName']),
        ]);
    }
}
