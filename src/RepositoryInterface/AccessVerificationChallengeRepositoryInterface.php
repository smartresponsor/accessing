<?php

# Copyright (c) 2025 Oleksandr Tishchenko / Marketing America Corp
declare(strict_types=1);

namespace App\Accessing\RepositoryInterface;

use App\Accessing\Entity\Access\AccessEntity;
use App\Accessing\Entity\AccessVerificationChallengeEntity;
use App\Accessing\ValueObject\AccessVerificationChallengeType;

/**
 * Defines the verification challenge repository interface type and its canonical responsibility within the Accessing component.
 */
interface AccessVerificationChallengeRepositoryInterface
{
    /**
     * Executes the save operation within the canonical Accessing component workflow.
     */
    public function save(AccessVerificationChallengeEntity $verificationChallenge, bool $flush = false): void;

    /**
     * Executes the find latest active for user operation within the canonical Accessing component workflow.
     */
    public function findLatestActiveForUser(AccessEntity $user, AccessVerificationChallengeType $challengeType): ?AccessVerificationChallengeEntity;

    /**
     * @return list<AccessVerificationChallengeEntity>
     */
    public function findExpiredActiveChallenges(\DateTimeImmutable $before): array;

    /**
     * Executes the cleanup expired consumed before operation within the canonical Accessing component workflow.
     */
    public function cleanupExpiredConsumedBefore(\DateTimeImmutable $before): int;

    /**
     * Completes the accepted password-recovery challenge and every other still-active
     * password-recovery challenge for that user.
     *
     * The accepted row is claimed first by its id, owner, recovery type, and active
     * state. Exactly one updated row continues the transaction; zero rolls back without
     * retiring siblings. Remaining active recovery rows for that user are then completed,
     * and managed objects are aligned only after that claim. A challenge committed by
     * another transaction after this commit is outside this scope. This is not a
     * distributed lock.
     *
     * Returns false, and commits nothing, when the accepted row cannot be claimed or an
     * active recovery row would remain.
     */
    public function retireActivePasswordRecoveryChallenges(
        AccessEntity $user,
        AccessVerificationChallengeEntity $accepted,
    ): bool;
}
