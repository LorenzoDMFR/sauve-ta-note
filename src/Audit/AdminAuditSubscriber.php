<?php

namespace App\Audit;

use App\Entity\AllowedEmail;
use App\Entity\SchoolClass;
use App\Entity\Subject;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeEntityDeletedEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeEntityPersistedEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeEntityUpdatedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Admin history of the admin screens: creations, changes (each field, before and
 * after) and deletions of classes, accounts, subjects and class list addresses.
 * The line is saved in the same flush as the change.
 */
final class AdminAuditSubscriber implements EventSubscriberInterface
{
    /** Fields followed, with their French name. */
    private const FIELDS = [
        User::class => ['firstName' => 'prénom', 'lastName' => 'nom', 'schoolClass' => 'classe', 'isActive' => 'actif', 'isAdmin' => 'admin école', 'administeredClasses' => 'admin de', 'isPaused' => 'en pause', 'seatsPerSlot' => 'places', 'tutorSubjects' => 'tuteur en'],
        SchoolClass::class => ['name' => 'nom', 'schoolYear' => 'année', 'planningIcsUrl' => 'flux ICS', 'isArchived' => 'archivée', 'admins' => 'admins'],
        Subject::class => ['name' => 'nom', 'schoolClass' => 'classe', 'isActive' => 'active'],
        AllowedEmail::class => ['email' => 'adresse', 'schoolClass' => 'classe'],
    ];

    public function __construct(
        private readonly AdminLogger $logger,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            BeforeEntityPersistedEvent::class => 'onCreate',
            BeforeEntityUpdatedEvent::class => 'onUpdate',
            BeforeEntityDeletedEvent::class => 'onDelete',
        ];
    }

    public function onCreate(BeforeEntityPersistedEvent $event): void
    {
        $entity = $event->getEntityInstance();
        match (true) {
            $entity instanceof SchoolClass => $this->logger->record('class.created', sprintf('Classe %s créée', $entity->getLabel()), null),
            $entity instanceof Subject => $this->logger->record('subject.created', sprintf('Matière « %s » créée dans %s', $entity->getName(), $entity->getSchoolClass()?->getName()), $entity->getSchoolClass()),
            $entity instanceof AllowedEmail => $this->logger->record('email.created', sprintf('%s ajoutée à la liste de %s', $entity->getEmail(), $entity->getSchoolClass()?->getName()), $entity->getSchoolClass()),
            default => null,
        };
    }

    public function onUpdate(BeforeEntityUpdatedEvent $event): void
    {
        $entity = $event->getEntityInstance();
        $fields = self::FIELDS[$entity::class] ?? null;
        if (null === $fields) {
            return;
        }
        $changes = $this->changes($entity, $fields);
        if ([] === $changes) {
            return;
        }
        $list = implode(', ', array_keys($changes));
        match (true) {
            $entity instanceof User => $this->logger->record('user.updated', sprintf('Compte de %s modifié : %s', $entity->getFullName(), $list), $entity->getSchoolClass(), $changes),
            $entity instanceof SchoolClass => $this->logger->record('class.updated', sprintf('Classe %s modifiée : %s', $entity->getLabel(), $list), $entity, $changes),
            $entity instanceof Subject => $this->logger->record('subject.updated', sprintf('Matière « %s » modifiée : %s', $entity->getName(), $list), $entity->getSchoolClass(), $changes),
            $entity instanceof AllowedEmail => $this->logger->record('email.updated', sprintf('Adresse %s modifiée : %s', $entity->getEmail(), $list), $entity->getSchoolClass(), $changes),
            default => null,
        };
    }

    public function onDelete(BeforeEntityDeletedEvent $event): void
    {
        $entity = $event->getEntityInstance();
        if ($entity instanceof AllowedEmail) {
            $this->logger->record('email.deleted', sprintf('%s retirée de la liste de %s', $entity->getEmail(), $entity->getSchoolClass()?->getName()), $entity->getSchoolClass());
        }
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, array{before: mixed, after: mixed}> French field name => values
     */
    private function changes(object $entity, array $fields): array
    {
        $uow = $this->em->getUnitOfWork();
        $uow->computeChangeSets();
        $changeSet = $uow->getEntityChangeSet($entity);
        $changes = [];
        foreach ($fields as $field => $label) {
            if (isset($changeSet[$field])) {
                [$before, $after] = $changeSet[$field];
            } else {
                $value = $this->em->getClassMetadata($entity::class)->getFieldValue($entity, $field);
                if (!$value instanceof PersistentCollection || !$value->isDirty()) {
                    continue;
                }
                [$before, $after] = [$value->getSnapshot(), $value->toArray()];
            }
            // The feed address is a secret: never copied into the history.
            $changes[$label] = 'planningIcsUrl' === $field
                ? ['before' => null === $before ? null : 'adresse secrète', 'after' => null === $after ? null : 'nouvelle adresse secrète']
                : ['before' => self::plain($before), 'after' => self::plain($after)];
        }

        return array_filter($changes, static fn (array $c): bool => $c['before'] !== $c['after']);
    }

    private static function plain(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_values(array_map(self::plain(...), $value)),
            $value instanceof User => $value->getFullName(),
            $value instanceof \Stringable => (string) $value,
            $value instanceof \DateTimeInterface => $value->format('d/m/Y H:i'),
            default => $value,
        };
    }
}
