<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\Organization;
use Libok\Framework\Controllers\BaseController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings of the current organization.
 */
final class OrganizationController extends BaseController
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function security(Request $request): Response
    {
        return $this->json(['two_factor_required' => $this->organization($request)->requiresTwoFactor()]);
    }

    public function updateSecurity(Request $request): Response
    {
        $required = $request->request->all()['two_factor_required'] ?? null;
        if (!is_bool($required)) {
            return $this->error('two_factor_required must be true or false.', 400);
        }
        // Otherwise the owner would shut themselves out with everyone else.
        if ($required && $request->attributes->get('auth_two_factor') !== true) {
            return $this->error('Set up two-factor sign-in for your own account first.', 409, 'organization.own_two_factor_required');
        }
        $organization = $this->organization($request);
        $organization->setTwoFactorRequired($required);
        $this->entityManager->flush();
        $request->attributes->set('audit_action', 'api.organization.security_changed');
        $request->attributes->set('audit_object_id', $organization->getId());

        return $this->security($request);
    }

    private function organization(Request $request): Organization
    {
        $organization = $request->attributes->get('tenant');

        return $organization instanceof Organization ? $organization : throw new \LogicException('The tenant middleware is required.');
    }
}
