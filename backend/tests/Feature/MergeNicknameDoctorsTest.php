<?php

namespace Tests\Feature;

use App\Console\Commands\ImportStgGrade;
use App\Models\Appointment;
use App\Models\Professional;
use App\Models\QueueEntry;
use App\Models\ScheduleConflict;
use App\Models\ScheduleException;
use App\Models\ScheduleWindow;
use App\Models\ServiceOffering;
use App\Models\User;
use App\Services\Stg\LegacyNameNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MergeNicknameDoctorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_nao_funde_apelido_com_consulta_confirmada(): void
    {
        $nickname = $this->professional('DR. CARLOS MOTA');
        $real = $this->professional('CARLOS JOSE MOTA DE LIMA', '123');
        $offering = $this->offering($nickname);

        Appointment::factory()->create([
            'service_offering_id' => $offering->id,
            'status' => 'CONFIRMED',
        ]);

        $this->artisan('stg:merge-nickname-doctors', ['--commit' => true])
            ->expectsOutputToContain('mantidos_com_agendamento')
            ->assertSuccessful();

        $this->assertNull($nickname->fresh()->deleted_at);
        $this->assertNull($offering->fresh()->deleted_at);
        $this->assertDatabaseMissing('service_offerings', [
            'professional_id' => $real->id,
        ]);
    }

    public function test_nao_funde_apelido_com_fila(): void
    {
        $nickname = $this->professional('DR. CARLOS MOTA');
        $real = $this->professional('CARLOS JOSE MOTA DE LIMA', '123');
        $offering = $this->offering($nickname);

        QueueEntry::factory()->create([
            'unit_id' => $offering->unit_id,
            'service_offering_id' => $offering->id,
            'service_date' => now()->toDateString(),
            'checked_in_at' => now(),
            'original_sequence' => 1,
            'status' => 'WAITING',
        ]);

        $this->artisan('stg:merge-nickname-doctors', ['--commit' => true])
            ->assertSuccessful();

        $this->assertNull($nickname->fresh()->deleted_at);
        $this->assertNull($offering->fresh()->deleted_at);
        $this->assertDatabaseMissing('service_offerings', [
            'professional_id' => $real->id,
        ]);
    }

    public function test_move_excecoes_e_conflitos_para_a_oferta_do_medico_real(): void
    {
        $nickname = $this->professional('DR. CARLOS MOTA');
        $real = $this->professional('CARLOS JOSE MOTA DE LIMA', '123');
        $offering = $this->offering($nickname);
        $window = ScheduleWindow::factory()->create([
            'service_offering_id' => $offering->id,
        ]);
        $exception = ScheduleException::factory()->create([
            'service_offering_id' => $offering->id,
        ]);
        $conflict = ScheduleConflict::create([
            'service_offering_id' => $offering->id,
            'schedule_window_id' => $window->id,
            'schedule_exception_id' => $exception->id,
            'reason' => 'Janela alterada',
            'affected' => [],
            'status' => 'OPEN',
            'created_by' => User::factory()->create()->id,
        ]);

        $this->artisan('stg:merge-nickname-doctors', ['--commit' => true])
            ->assertSuccessful();

        $target = ServiceOffering::query()
            ->where('professional_id', $real->id)
            ->firstOrFail();

        $this->assertSame($target->id, $window->fresh()->service_offering_id);
        $this->assertSame($target->id, $exception->fresh()->service_offering_id);
        $this->assertSame($target->id, $conflict->fresh()->service_offering_id);
        $this->assertSoftDeleted('service_offerings', ['id' => $offering->id]);
    }

    public function test_agenda_desativada_continua_desativada_apos_a_fusao(): void
    {
        $nickname = $this->professional('DR. CARLOS MOTA');
        $real = $this->professional('CARLOS JOSE MOTA DE LIMA', '123');
        $offering = $this->offering($nickname, ['active' => false]);

        $this->artisan('stg:merge-nickname-doctors', ['--commit' => true])
            ->assertSuccessful();

        $target = ServiceOffering::query()
            ->where('professional_id', $real->id)
            ->firstOrFail();

        $this->assertFalse($target->active);
        $this->assertSoftDeleted('service_offerings', ['id' => $offering->id]);
    }

    public function test_homonimos_exatos_nao_escolhem_um_medico_arbitrario(): void
    {
        $nickname = $this->professional('CARLOS JOSE MOTA');
        $this->professional('CARLOS JOSE MOTA', '123');
        $this->professional('CARLOS JOSE MOTA', '456');
        $offering = $this->offering($nickname);

        $this->artisan('stg:merge-nickname-doctors', ['--commit' => true])
            ->assertSuccessful();

        $this->assertNull($nickname->fresh()->deleted_at);
        $this->assertNull($offering->fresh()->deleted_at);
    }

    public function test_opcao_prune_nicknames_foi_removida(): void
    {
        $command = Artisan::all()['stg:import-grade'];

        $this->assertFalse($command->getDefinition()->hasOption('prune-nicknames'));
    }

    public function test_mapa_de_agenda_ignora_agenda_com_dois_medicos(): void
    {
        $command = app(ImportStgGrade::class);
        $method = new \ReflectionMethod($command, 'buildAgendaDoctorMap');
        $method->setAccessible(true);

        $map = $method->invoke($command, [
            (object) ['agenda_id' => 1, 'medico_agenda' => '10'],
            (object) ['agenda_id' => 1, 'medico_agenda' => '20'],
            (object) ['agenda_id' => 2, 'medico_agenda' => '10'],
        ], ['10' => 'prof-1', '20' => 'prof-2']);

        $property = new \ReflectionProperty($command, 'agendaConflicts');
        $property->setAccessible(true);
        $conflicts = $property->getValue($command);

        $this->assertSame(['2' => 'prof-1'], $map);
        $this->assertSame(['1'], $conflicts);
    }

    private function professional(string $name, ?string $legacyId = null): Professional
    {
        return Professional::factory()->create([
            'name' => $name,
            'search_name' => LegacyNameNormalizer::key($name),
            'legacy_id' => $legacyId,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function offering(Professional $professional, array $attributes = []): ServiceOffering
    {
        return ServiceOffering::factory()->create([
            'professional_id' => $professional->id,
            ...$attributes,
        ]);
    }
}
