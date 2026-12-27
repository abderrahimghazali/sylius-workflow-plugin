<?php

declare(strict_types=1);

namespace Abderrahim\SyliusWorkflowPlugin\Command;

use Abderrahim\SyliusWorkflowPlugin\Enum\TriggerEvent;
use Abderrahim\SyliusWorkflowPlugin\Listener\TriggerListenerManager;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'sylius-workflow:trigger:birthdays',
    description: 'Fires the customer.birthday trigger for customers whose birthday is today. Run once a day.',
)]
final class TriggerBirthdaysCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TriggerListenerManager $triggerManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $today = new \DateTimeImmutable('today');

        // MONTH() and DAY() are DQL functions registered by Sylius
        $customerIds = $this->entityManager->createQueryBuilder()
            ->select('c.id')
            ->from(CustomerInterface::class, 'c')
            ->where('c.birthday IS NOT NULL')
            ->andWhere('MONTH(c.birthday) = :month')
            ->andWhere('DAY(c.birthday) = :day')
            ->setParameter('month', (int) $today->format('n'))
            ->setParameter('day', (int) $today->format('j'))
            ->getQuery()
            ->getSingleColumnResult();

        foreach ($customerIds as $customerId) {
            $this->triggerManager->trigger(
                TriggerEvent::CustomerBirthday,
                $this->entityManager->find(CustomerInterface::class, $customerId),
            );
        }

        $output->writeln(sprintf('Birthday trigger fired for %d customer(s).', \count($customerIds)));

        return Command::SUCCESS;
    }
}
