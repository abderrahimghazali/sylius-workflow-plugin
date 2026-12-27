<?php

declare(strict_types=1);

namespace Abderrahim\SyliusWorkflowPlugin\Listener;

use Abderrahim\SyliusWorkflowPlugin\Entity\WorkflowTriggerLog;
use Abderrahim\SyliusWorkflowPlugin\Enum\TriggerEvent;
use Abderrahim\SyliusWorkflowPlugin\Graph\WorkflowContext;
use Abderrahim\SyliusWorkflowPlugin\Graph\WorkflowExecutor;
use Abderrahim\SyliusWorkflowPlugin\Repository\WorkflowCampaignRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\Workflow\Event\Event as WorkflowEvent;

// Cancel, ship and payment failure are state machine transitions: Sylius dispatches no resource event for them.
#[AsEventListener(event: 'sylius.order.post_complete', method: 'onOrderCompleted')]
#[AsEventListener(event: 'workflow.sylius_order.completed.cancel', method: 'onOrderCancelled')]
#[AsEventListener(event: 'workflow.sylius_order_shipping.completed.ship', method: 'onOrderShipped')]
#[AsEventListener(event: 'sylius.customer.post_register', method: 'onCustomerRegistered')]
#[AsEventListener(event: 'workflow.sylius_payment.completed.fail', method: 'onPaymentFailed')]
#[AsEventListener(event: 'sylius_loyalty.tier_upgraded', method: 'onLoyaltyTierUpgraded')]
final class TriggerListenerManager
{
    public function __construct(
        private readonly WorkflowCampaignRepository $campaignRepository,
        private readonly WorkflowExecutor $executor,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onOrderCompleted(GenericEvent $event): void
    {
        $this->trigger(TriggerEvent::OrderCompleted, $event->getSubject());
    }

    public function onOrderCancelled(WorkflowEvent $event): void
    {
        $this->trigger(TriggerEvent::OrderCancelled, $event->getSubject());
    }

    public function onOrderShipped(WorkflowEvent $event): void
    {
        $this->trigger(TriggerEvent::OrderShipped, $event->getSubject());
    }

    public function onCustomerRegistered(GenericEvent $event): void
    {
        $this->trigger(TriggerEvent::CustomerRegistered, $event->getSubject());
    }

    public function onPaymentFailed(WorkflowEvent $event): void
    {
        $payment = $event->getSubject();

        $this->trigger(TriggerEvent::PaymentFailed, $payment instanceof PaymentInterface ? $payment->getOrder() : null);
    }

    /**
     * Dispatched by abderrahimghazali/sylius-loyalty-plugin with the loyalty account as subject.
     */
    public function onLoyaltyTierUpgraded(GenericEvent $event): void
    {
        $account = $event->getSubject();

        $this->trigger(
            TriggerEvent::LoyaltyTierUpgraded,
            \is_object($account) && method_exists($account, 'getCustomer') ? $account->getCustomer() : null,
        );
    }

    /**
     * @param bool $oncePerSubject fire at most once per subject instead of once per subject per day
     */
    public function trigger(TriggerEvent $triggerEvent, mixed $subject, bool $oncePerSubject = false): void
    {
        if (!\is_object($subject)) {
            return;
        }

        $subjectId = method_exists($subject, 'getId') ? (int) $subject->getId() : 0;
        $channel = $this->resolveChannel($subject);

        $campaigns = $this->campaignRepository->findActiveByTriggerEvent($triggerEvent->value);

        foreach ($campaigns as $campaign) {
            try {
                // Deduplication check
                $dedupKey = WorkflowTriggerLog::generateDedupKey(
                    $campaign->getId(),
                    $triggerEvent->value,
                    $subjectId,
                );

                $existing = $this->entityManager->getRepository(WorkflowTriggerLog::class)->findOneBy(
                    $oncePerSubject
                        ? ['campaign' => $campaign, 'eventName' => $triggerEvent->value, 'subjectId' => $subjectId]
                        : ['dedupKey' => $dedupKey],
                );

                if ($existing !== null) {
                    $this->logger->debug('Workflow trigger deduplicated.', [
                        'campaign' => $campaign->getId(),
                        'event' => $triggerEvent->value,
                        'subjectId' => $subjectId,
                    ]);
                    continue;
                }

                // Inserted through the connection: a duplicate key on an ORM flush would close the
                // entity manager for the rest of the request.
                try {
                    $this->entityManager->getConnection()->insert(
                        $this->entityManager->getClassMetadata(WorkflowTriggerLog::class)->getTableName(),
                        [
                            'campaign_id' => $campaign->getId(),
                            'event_name' => $triggerEvent->value,
                            'subject_id' => $subjectId,
                            'triggered_at' => new \DateTimeImmutable(),
                            'dedup_key' => $dedupKey,
                        ],
                        ['triggered_at' => Types::DATETIME_IMMUTABLE],
                    );
                } catch (UniqueConstraintViolationException) {
                    $this->logger->debug('Workflow trigger deduplicated (race condition caught).', [
                        'campaign' => $campaign->getId(),
                    ]);
                    continue;
                }

                // Execute workflow
                $context = new WorkflowContext(
                    event: $triggerEvent->value,
                    subject: $subject,
                    channel: $channel,
                );

                $this->executor->execute($campaign, $context);
            } catch (\Throwable $e) {
                $this->logger->error('Workflow execution failed.', [
                    'campaign' => $campaign->getId(),
                    'event' => $triggerEvent->value,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function resolveChannel(object $subject): string
    {
        if ($subject instanceof OrderInterface && $subject->getChannel() !== null) {
            return $subject->getChannel()->getCode() ?? 'default';
        }

        return 'default';
    }
}
