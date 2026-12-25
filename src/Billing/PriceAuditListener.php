<?php

declare(strict_types=1);

namespace App\Billing;

use App\Entity\PriceAudit;
use App\Entity\PricePlan;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Writes every change of a price plan to price_audit, in the transaction of the change. */
#[AsDoctrineListener(Events::onFlush)]
final readonly class PriceAuditListener
{
    private const array FIELDS = ['includedUnits' => 'included_units', 'pricePer1000' => 'price_per_1000'];

    public function __construct(private TokenStorageInterface $tokens)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $entityManager = $event->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        // A command has no user.
        $actor = $this->tokens->getToken()?->getUserIdentifier() ?? 'console';

        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates()] as $plan) {
            if (!$plan instanceof PricePlan) {
                continue;
            }
            $new = $old = ['valid_from' => $plan->validFrom->format('Y-m-d')];
            $changes = $unitOfWork->getEntityChangeSet($plan);
            foreach (self::FIELDS as $field => $name) {
                $new[$name] = $plan->{$field};
                $old[$name] = $changes[$field][0] ?? $plan->{$field};
            }
            $isNew = $unitOfWork->isScheduledForInsert($plan);
            $audit = new PriceAudit($plan->tenant, $actor, $isNew ? null : $old, $new, new \DateTimeImmutable());
            $entityManager->persist($audit);
            $unitOfWork->computeChangeSet($entityManager->getClassMetadata(PriceAudit::class), $audit);
        }
    }
}
