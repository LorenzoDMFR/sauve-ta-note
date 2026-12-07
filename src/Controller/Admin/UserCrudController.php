<?php

namespace App\Controller\Admin;

use App\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/** Accounts are created at the first login; here admins promote, suspend or edit them. */
final class UserCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Étudiant')->setEntityLabelInPlural('Étudiants')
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
        yield EmailField::new('email', 'Adresse')->setFormTypeOption('disabled', true);
        yield TextField::new('firstName', 'Prénom');
        yield TextField::new('lastName', 'Nom');
        yield BooleanField::new('isAdmin', 'Admin');
        yield BooleanField::new('isActive', 'Actif')->setHelp('Décocher pour suspendre le compte.');
        yield BooleanField::new('isPaused', 'En pause')->hideOnIndex();
        yield IntegerField::new('seatsPerSlot', 'Places par créneau')->hideOnIndex();
        yield AssociationField::new('tutorSubjects', 'Tuteur en')->setFormTypeOption('by_reference', false);
        yield DateTimeField::new('createdAt', 'Inscrit le')->hideOnForm()->setTimezone('Europe/Paris');
    }
}
