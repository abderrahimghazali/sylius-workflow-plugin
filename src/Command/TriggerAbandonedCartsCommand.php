<?php

declare(strict_types=1);

namespace Abderrahim\SyliusWorkflowPlugin\Command;

use Abderrahim\SyliusWorkflowPlugin\Enum\TriggerEvent;
use Abderrahim\SyliusWorkflowPlugin\Listener\TriggerListenerManager;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'sylius-workflow:trigger:abandoned-carts',
    description: 'Fires the cart.abandoned trigger for carts with a known customer that have been idle. Run every few minutes.',
)]
final class TriggerAbandonedCartsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TriggerListenerManager $triggerManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('idle', null, InputOption::VALUE_REQUIRED, 'Minutes without any change before a cart counts as abandoned', '60')
            ->addOption('max-age', null, InputOption::VALUE_REQUIRED, 'Ignore carts idle for more than this many minutes', '1440')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $idle = max(1, (int) $input->getOption('idle'));
        $maxAge = max($idle, (int) $input->getOption('max-age'));

        $cartIds = $this->entityManager->createQueryBuilder()
            ->select('o.id')
            ->from(OrderInterface::class, 'o')
            ->where('o.state = :state')
            ->andWhere('o.customer IS NOT NULL')
            ->andWhere('o.items IS NOT EMPTY')
            ->andWhere('o.updatedAt <= :idleSince')
            ->andWhere('o.updatedAt >= :oldest')
            ->setParameter('state', OrderInterface::STATE_CART)
            ->setParameter('idleSince', new \DateTime(sprintf('-%d minutes', $idle)))
            ->setParameter('oldest', new \DateTime(sprintf('-%d minutes', $maxAge)))
            ->getQuery()
            ->getSingleColumnResult();

        foreach ($cartIds as $cartId) {
            $this->triggerManager->trigger(
                TriggerEvent::CartAbandoned,
                $this->entityManager->find(OrderInterface::class, $cartId),
                oncePerSubject: true,
            );
        }

        $output->writeln(sprintf('Abandoned cart trigger fired for %d cart(s).', \count($cartIds)));

        return Command::SUCCESS;
    }
}
