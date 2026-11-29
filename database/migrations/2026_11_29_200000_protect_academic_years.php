<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        $anneesActives = DB::table('annees_academiques')
            ->where('active', true)
            ->orderByDesc('date_debut')
            ->orderByDesc('id')
            ->pluck('id');

        foreach ($anneesActives->skip(1) as $id) {
            DB::table('annees_academiques')->where('id', $id)->update(['active' => false]);
        }

        if ($driver === 'sqlite') {
            DB::unprepared('CREATE UNIQUE INDEX annees_academiques_single_active ON annees_academiques (active) WHERE active = 1');
            DB::unprepared(<<<'SQL'
CREATE TRIGGER annees_academiques_insert_guard
BEFORE INSERT ON annees_academiques
WHEN (NEW.active = 1 AND EXISTS (SELECT 1 FROM annees_academiques WHERE active = 1))
  OR EXISTS (
      SELECT 1 FROM annees_academiques
      WHERE date_debut <= NEW.date_fin AND date_fin >= NEW.date_debut
  )
BEGIN
    SELECT RAISE(ABORT, 'Academic year conflicts with an existing year');
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER annees_academiques_update_guard
BEFORE UPDATE ON annees_academiques
WHEN (NEW.active = 1 AND EXISTS (
        SELECT 1 FROM annees_academiques WHERE active = 1 AND id <> NEW.id
      ))
  OR ((NEW.date_debut <> OLD.date_debut OR NEW.date_fin <> OLD.date_fin)
      AND EXISTS (
          SELECT 1 FROM annees_academiques
          WHERE id <> NEW.id AND date_debut <= NEW.date_fin AND date_fin >= NEW.date_debut
      ))
BEGIN
    SELECT RAISE(ABORT, 'Academic year conflicts with an existing year');
END
SQL);

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
ALTER TABLE annees_academiques
    ADD COLUMN active_slot TINYINT GENERATED ALWAYS AS (CASE WHEN active = 1 THEN 1 ELSE NULL END) STORED,
    ADD UNIQUE INDEX annees_academiques_single_active (active_slot)
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER annees_academiques_insert_guard
BEFORE INSERT ON annees_academiques
FOR EACH ROW
BEGIN
    IF (NEW.active = 1 AND EXISTS (SELECT 1 FROM annees_academiques WHERE active = 1))
       OR EXISTS (
           SELECT 1 FROM annees_academiques
           WHERE date_debut <= NEW.date_fin AND date_fin >= NEW.date_debut
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Academic year conflicts with an existing year';
    END IF;
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER annees_academiques_update_guard
BEFORE UPDATE ON annees_academiques
FOR EACH ROW
BEGIN
    IF (NEW.active = 1 AND EXISTS (SELECT 1 FROM annees_academiques WHERE active = 1 AND id <> NEW.id))
       OR ((NEW.date_debut <> OLD.date_debut OR NEW.date_fin <> OLD.date_fin)
           AND EXISTS (
           SELECT 1 FROM annees_academiques
           WHERE id <> NEW.id AND date_debut <= NEW.date_fin AND date_fin >= NEW.date_debut
           )) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Academic year conflicts with an existing year';
    END IF;
END
SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS annees_academiques_insert_guard');
            DB::unprepared('DROP TRIGGER IF EXISTS annees_academiques_update_guard');

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::unprepared('ALTER TABLE annees_academiques DROP INDEX annees_academiques_single_active, DROP COLUMN active_slot');
            } elseif ($driver === 'sqlite') {
                DB::unprepared('DROP INDEX IF EXISTS annees_academiques_single_active');
            }
        }
    }
};
