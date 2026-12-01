<?php

/*
 * Copyright (c) 2025-2026 Netresearch DTT GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Service;

use Netresearch\NrRepurpose\Domain\Model\Job;
use Netresearch\NrRepurpose\Domain\Repository\JobRepository;
use Netresearch\NrRepurpose\Exception\MissingJobUidException;
use Netresearch\NrRepurpose\Persistence\JobProcessingRepository;
use Netresearch\NrRepurpose\Queue\Message\GenerateArtifactsMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

/**
 * Persists a new Job (Extbase, request context) and dispatches the generation message.
 * Extracted from the controller so the create flow is testable without an Extbase request.
 */
final readonly class JobSubmissionService
{
    public function __construct(
        private JobRepository $jobRepository,
        private PersistenceManagerInterface $persistenceManager,
        private MessageBusInterface $bus,
        private JobProcessingRepository $processing,
    ) {}

    /**
     * @param int $sourceFileUid the sys_file of a pdf_fal job picked in the form; 0 for any other job
     *
     * @return int the new job uid
     */
    public function submit(Job $job, int $beUser, int $sourceFileUid = 0): int
    {
        $job->setBeUser($beUser);
        // The video is made from the story slides: asking for it asks for the story.
        if ($job->isWantVideo()) {
            $job->setWantStory(true);
        }

        $this->jobRepository->add($job);
        $this->persistenceManager->persistAll(); // ensure uid before dispatch

        // persistAll() above assigns the uid, but getUid() stays nullable in the
        // Extbase base class, so the value has to be narrowed before it is put
        // into a message that declares int.
        $jobUid = $job->getUid();
        if ($jobUid === null) {
            throw new MissingJobUidException('The job has no uid after persisting', 1755000202);
        }

        // Before the dispatch: the worker reads the reference as soon as the message is queued.
        if ($sourceFileUid > 0) {
            $this->processing->attachSourcePdf($jobUid, $sourceFileUid);
        }

        $this->dispatch($jobUid);

        return $jobUid;
    }

    /**
     * Another run of a failed job. Its failed artifact rows go first: generation clears them
     * anyway, but a run that fails earlier would leave the old reasons beside the new one.
     * The source is read and every model call made and billed again; nothing is reused.
     *
     * @return bool false when the job was no longer failed, so no second run starts
     */
    public function retry(int $jobUid): bool
    {
        if (!$this->processing->requeueFailed($jobUid)) {
            return false;
        }

        $this->processing->deleteArtifactsForJob($jobUid);
        $this->dispatch($jobUid);

        return true;
    }

    private function dispatch(int $jobUid): void
    {
        // Pin the transport explicitly: TYPO3's TransportLocator (unlike Symfony's
        // SendersLocator) does NOT treat the '*' routing entry as a fallback — it
        // yields a sender for EVERY matching routing type. With core's default
        // routing ('*' => 'default' = SyncTransport) plus a doctrine entry for this
        // message, every dispatch would run the whole generation synchronously
        // inside the web request (blocking it for minutes on a PHP-FPM container
        // that lacks the generation binaries) AND queue it for the worker — two
        // racing executions per job. TransportNamesStamp takes the locator's
        // exclusive first branch, so the message goes to the doctrine queue only.
        $this->bus->dispatch(
            new GenerateArtifactsMessage($jobUid),
            [new TransportNamesStamp(['doctrine'])],
        );
    }
}
