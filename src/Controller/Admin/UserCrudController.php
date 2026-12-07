<?php

namespace App\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * Accounts are created at the first login; here admins suspend or edit them.
 * Only school admins name admins (school or class).
 *
 * @extends ClassScopedCrudController<User>
 */
final class UserCrudController extends ClassScopedCrudController
{
    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Étudiant')->setEntityLabelInPlural('Étudiants')
            ->setDefaultSort(['lastName' => 'ASC'])
            ->setSearchFields(['email', 'firstName', 'lastName']);
    }

    public function configureActions(Actions $actions): Actions
    {
        // No creation (first login does it) and no hard delete (suspend instead, or the student deletes the account).
        return $actions->disable(Action::NEW, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFields(string $pageName): iterable
    {
        $managed = $this->classes->managed();

        yield EmailField::new('email', 'Adresse')->setFormTypeOption('disabled', true);
        yield TextField::new('firstName', 'Prénom');
        yield TextField::new('lastName', 'Nom');
        yield $this->classField()->setHelp('Changer de classe retire les matières de tuteur de l’ancienne classe.');
        yield BooleanField::new('isActive', 'Actif')->setHelp('Décocher pour suspendre le compte.');
        yield BooleanField::new('isAdmin', 'Admin école')->setPermission('ROLE_ADMIN')->hideOnIndex();
        yield AssociationField::new('administeredClasses', 'Admin de')
            ->setPermission('ROLE_ADMIN')
            ->setFormTypeOption('by_reference', false)
            ->setHelp('Classes que cette personne gère (créneaux, liste, matières, suivi).');
        yield BooleanField::new('isPaused', 'En pause')->hideOnIndex();
        yield IntegerField::new('seatsPerSlot', 'Places par créneau')->hideOnIndex();
        yield AssociationField::new('tutorSubjects', 'Tuteur en')
            ->setFormTypeOption('by_reference', false)
            ->setHelp('Seules les matières de la classe de l’étudiant sont gardées.')
            ->setQueryBuilder(static fn (QueryBuilder $qb): QueryBuilder => $qb
                ->andWhere([] === $managed ? '1 = 0' : 'entity.schoolClass IN (:managed)')
                ->setParameter('managed', $managed));
        yield DateTimeField::new('createdAt', 'Inscrit le')->hideOnForm()->setTimezone('Europe/Paris');
    }
}
