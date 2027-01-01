<?php

declare(strict_types=1);

namespace Libok\Application\UseCases;

use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\UserRepositoryInterface;

class UpdateUserUseCase
{
    public function __construct(private readonly UserRepositoryInterface $userRepository)
    {
    }

    /**
     * The email is the way back into an account, so only its owner changes it
     * (ChangeEmailUseCase). Here it may be left out, or sent as it is.
     *
     * @throws \DomainException if the email is another one
     */
    public function execute(string $id, string $name, ?string $email = null): ?User
    {
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return null;
        }

        $name = trim($name);
        if ($name === '' || strlen($name) > 255) {
            throw new \InvalidArgumentException('Name is required.');
        }
        if ($email !== null && strtolower(trim($email)) !== $user->getEmail()) {
            throw new \DomainException('Only the owner of an account can change its email.');
        }

        $user->setName($name);
        $this->userRepository->save($user);

        return $user;
    }
}
