<?php

namespace App\Controller\Admin;

use App\Entity\AllowedEmail;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;

/**
 * The class lists: the address of a student decides their class.
 *
 * @extends ClassScopedCrudController<AllowedEmail>
 */
final class AllowedEmailCrudController extends ClassScopedCrudController
{
    public static function getEntityFqcn(): string
    {
        return AllowedEmail::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Adresse autorisée')->setEntityLabelInPlural('Adresses autorisées')
            ->setDefaultSort(['email' => 'ASC'])
            ->setPageTitle(Crud::PAGE_INDEX, 'Listes des classes');
    }

    public function createEntity(string $entityFqcn): AllowedEmail
    {
        return new AllowedEmail('', $this->defaultClass());
    }

    public function configureFields(string $pageName): iterable
    {
        yield EmailField::new('email', 'Adresse');
        yield $this->classField();
        yield DateTimeField::new('createdAt', 'Ajoutée le')->hideOnForm()->setTimezone('Europe/Paris');
    }
}
