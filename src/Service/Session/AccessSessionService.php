<?php

# Copyright (c) 2025 Oleksandr Tishchenko / Marketing America Corp
declare(strict_types=1);

namespace App\Accessing\Service\Session;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessSessionEntity;
use App\Accessing\RepositoryInterface\AccessSessionRepositoryInterface;
use App\Accessing\ServiceInterface\SecurityEvent\AccessSecurityEventServiceInterface;
use App\Accessing\ServiceInterface\Session\AccessSessionServiceInterface;
use App\Accessing\ValueObject\AccessSecurityEventSeverity;
use App\Accessing\ValueObject\AccessSecurityEventType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Defines the session service type and its canonical responsibility within the Accessing component.
 */
final readonly class AccessSessionService implements AccessSessionServiceInterface
{
    /**
     * Initializes the collaborators required by this Accessing runtime responsibility.
     */
    public function __construct(
        private AccessSessionRepositoryInterface $userSessionRepository,
        private AccessSecurityEventServiceInterface $securityEventService,
        private int $accessingSessionMaxIdleDays,
    ) {
    }

    /**
     * Ensure the current request session is registered and marked as active.
     */
    public function registerSession(AccessEntity $user, Request $request, bool $flush = true): void
    {
        $session = $request->getSession();
        $sessionIdentifier = $session->getId();
        $userSession = $this->userSessionRepository->findOneBySessionIdentifier($sessionIdentifier);

        if (!$userSession instanceof AccessSessionEntity) {
            $userSession = new AccessSessionEntity(
                $user,
                $sessionIdentifier,
                $request->getClientIp(),
                $request->headers->get('User-Agent'),
            );

            $user->addUserSession($userSession);
            $this->userSessionRepository->save($userSession);
        }

        $userSession->touch();
        $this->userSessionRepository->save($userSession, false);

        $this->securityEventService->record(
            AccessSecurityEventType::SessionRegistered,
            AccessSecurityEventSeverity::Info,
            $user,
            $request,
            ['sessionIdentifier' => $sessionIdentifier],
            false,
        );

        if ($flush) {
            $this->userSessionRepository->save($userSession, true);
        }
    }

    /**
     * Invalidate the currently active session for the user when it belongs to the same user.
     */
    public function invalidateCurrentSession(AccessEntity $user, SessionInterface $session): void
    {
        $userSession = $this->userSessionRepository->findOneBySessionIdentifier($session->getId());

        if ($userSession instanceof AccessSessionEntity && $this->sameAccount($userSession->getUser(), $user)) {
            $userSession->invalidate();
            $this->userSessionRepository->save($userSession, true);
        }
    }

    /**
     * A reloaded account is the same account when both rows share a persisted id.
     * An unsaved account still has to be the same object, so a different guest cannot match it.
     */
    private function sameAccount(?AccessEntity $recorded, AccessEntity $actor): bool
    {
        if (!$recorded instanceof AccessEntity) {
            return false;
        }

        if ($recorded === $actor) {
            return true;
        }

        $recordedId = $recorded->getId();

        return null !== $recordedId && $recordedId === $actor->getId();
    }

    /**
     * Invalidate all active sessions except the current one.
     */
    public function invalidateOtherSessions(AccessEntity $user, SessionInterface $session): int
    {
        return $this->userSessionRepository->invalidateOtherActiveSessions($user, $session->getId());
    }

    /**
     * Remove invalidated sessions older than configured retention.
     *
     * @throws \DateMalformedStringException
     */
    public function cleanupSessions(): int
    {
        return $this->userSessionRepository->cleanupInvalidatedBefore(
            new \DateTimeImmutable(sprintf('-%d days', $this->accessingSessionMaxIdleDays)),
        );
    }
}
