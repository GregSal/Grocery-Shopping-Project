<?php
declare(strict_types=1);

function duplicate_store(PDO $db, int $storeId, string $name): void
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name, 'UTF-8') > 80) {
        throw new DomainException('The store name must be between 1 and 80 characters.');
    }

    $db->beginTransaction();
    try {
        $store = db_row($db, 'SELECT sort_order FROM stores WHERE id = ?', [$storeId]);
        if ($store === null) {
            throw new DomainException('Store not found.');
        }
        if (db_row($db, 'SELECT id FROM stores WHERE name = ?', [$name]) !== null) {
            throw new DomainException('A store with that name already exists.');
        }

        db_exec($db, 'INSERT INTO stores (name, sort_order) VALUES (?, ?)', [$name, $store['sort_order']]);
        $newStoreId = (int)$db->lastInsertId();
        $sections = db_all($db,
            'SELECT id, name, sort_order FROM store_sections WHERE store_id = ? ORDER BY sort_order, id',
            [$storeId]);
        $sectionIds = [];
        foreach ($sections as $section) {
            db_exec($db, 'INSERT INTO store_sections (store_id, name, sort_order) VALUES (?, ?, ?)',
                [$newStoreId, $section['name'], $section['sort_order']]);
            $sectionIds[(int)$section['id']] = (int)$db->lastInsertId();
        }

        $placements = db_all($db, 'SELECT item_id, section_id FROM item_placements WHERE store_id = ?', [$storeId]);
        foreach ($placements as $placement) {
            $oldSectionId = (int)$placement['section_id'];
            if (!isset($sectionIds[$oldSectionId])) {
                throw new DomainException('A placement refers to a section outside this store. The store was not duplicated.');
            }
            db_exec($db, 'INSERT INTO item_placements (store_id, item_id, section_id) VALUES (?, ?, ?)',
                [$newStoreId, $placement['item_id'], $sectionIds[$oldSectionId]]);
        }
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
}
