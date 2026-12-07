<?php

namespace App\Controller\Admin;

use App\Entity\SchoolClass;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Classes and their admins: school admins only. A class is never deleted:
 * at the end of the year it is archived (read only) and new classes are created.
 *
 * @extends AbstractCrudController<SchoolClass>
 */
#[IsGranted('ROLE_ADMIN')]
final class SchoolClassCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return SchoolClass::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Classe')->setEntityLabelInPlural('Classes')
            ->setDefaultSort(['isArchived' => 'ASC', 'schoolYear' => 'DESC', 'name' => 'ASC'])
            ->setEntityPermission('ROLE_ADMIN')
            ->setHelp(Crud::PAGE_INDEX, 'Une classe = un groupe et une année. À la rentrée : crée les nouvelles classes, importe leurs listes d’adresses, puis archive les anciennes.');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->disable(Action::DELETE, Action::BATCH_DELETE);
    }

    public function createEntity(string $entityFqcn): SchoolClass
    {
        return new SchoolClass('', SchoolClass::schoolYearOf(new \DateTimeImmutable()));
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name', 'Classe')->setHelp('Par exemple FISA3C.');
        yield TextField::new('schoolYear', 'Année scolaire')->setHelp('Par exemple 2026-2027.');
        yield AssociationField::new('admins', 'Admins de la classe')
            ->setFormTypeOption('by_reference', false)
            ->setHelp('Ils gèrent les créneaux, la liste d’adresses, les matières et le suivi de cette classe.');
        yield TextField::new('planningIcsUrl', 'Adresse du flux ICS (WebAurion)')
            ->onlyOnForms()
            ->setHelp('Secrète : elle n’est jamais affichée ailleurs. Doit commencer par https://.');
        yield BooleanField::new('planningFeed', 'Planning configuré')->hideOnForm()->renderAsSwitch(false);
        yield DateTimeField::new('sync.lastSuccessAt', 'Dernière lecture du planning')->hideOnForm()->setTimezone('Europe/Paris');
        yield BooleanField::new('isArchived', 'Archivée')->setHelp('Une classe archivée reste consultable mais on ne peut plus y réserver ni créer de créneau.');
    }
}
