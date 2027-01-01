<?php

declare(strict_types=1);

namespace Libok\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Libok\Domain\Entities\Concerns\OrganizationOwned;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\TenantReference;
use Ramsey\Uuid\Uuid;

/**
 * An open invitation. The row is deleted when it is accepted or cancelled: what happened
 * stays in the audit log.
 */
#[ORM\Entity]
#[ORM\Table(name: 'organization_invitations')]
#[ORM\UniqueConstraint(name: 'uniq_organization_invitations_email', columns: ['organization_id', 'email'])]
#[ORM\UniqueConstraint(name: 'uniq_organization_invitations_token', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_organization_invitations_role', columns: ['organization_id', 'role_id'])]
#[ORM\Index(name: 'idx_organization_invitations_inviter', columns: ['invited_by'])]
#[TenantReference(column: 'role_id', target: OrganizationRole::class, onDelete: 'RESTRICT')]
class OrganizationInvitation
{
    use OrganizationOwned;

    public const VALID_FOR = '+7 days';

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(type: 'string', length: 255)]
    private string $email;

    /** The built-in role, or the level of the custom one. */
    #[ORM\Column(type: 'string', length: 20, enumType: MembershipRole::class)]
    private MembershipRole $role;

    #[ORM\Column(name: 'role_id', type: 'string', length: 36, nullable: true)]
    private ?string $roleId;

    /** Answers for the invitation: it stops working when they may no longer give this role. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'invited_by', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $invitedBy;

    /** Null until the email leaves: nobody can accept before. The token itself is never stored. */
    #[ORM\Column(name: 'token_hash', type: 'string', length: 64, nullable: true)]
    private ?string $tokenHash = null;

    /** Changes each time an email is asked for, so that an older request sends nothing. */
    #[ORM\Column(name: 'mailing_id', type: 'string', length: 36)]
    private string $mailingId;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: 'datetimetz_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'sent_at', type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        string $organizationId,
        string $email,
        MembershipRole|OrganizationRole $role,
        User $invitedBy,
    ) {
        $email = strtolower(trim($email));
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('A valid email is required.');
        }
        $this->id = Uuid::uuid4()->toString();
        $this->setOrganizationId($organizationId);
        $this->email = $email;
        $this->role = $role instanceof OrganizationRole ? $role->getLevel() : $role;
        $this->roleId = $role instanceof OrganizationRole ? $role->getId() : null;
        $this->createdAt = new \DateTimeImmutable();
        $this->askForEmail($invitedBy);
    }

    /**
     * Cancels the link sent before.
     */
    public function askForEmail(User $invitedBy): void
    {
        $this->invitedBy = $invitedBy;
        $this->mailingId = Uuid::uuid4()->toString();
        $this->tokenHash = null;
        $this->sentAt = null;
        $this->expiresAt = new \DateTimeImmutable(self::VALID_FOR);
    }

    /**
     * @return string the secret for the link. It can only be read here.
     */
    public function issueToken(): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->tokenHash = self::hash($token);
        $this->expiresAt = new \DateTimeImmutable(self::VALID_FOR);

        return $token;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function markSent(): void
    {
        $this->sentAt = new \DateTimeImmutable();
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getRole(): MembershipRole
    {
        return $this->role;
    }

    public function getRoleId(): ?string
    {
        return $this->roleId;
    }

    public function getInvitedBy(): User
    {
        return $this->invitedBy;
    }

    public function getTokenHash(): ?string
    {
        return $this->tokenHash;
    }

    public function getMailingId(): string
    {
        return $this->mailingId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }
}
