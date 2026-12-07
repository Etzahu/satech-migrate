<?php

namespace App\Providers;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Observers\PurchaseOrderObserver;
use App\Observers\UserObserver;
use App\Policies\MailLogPolicy;
use App\Services\ProductSimilarity\CompanyCatalogCandidateSource;
use App\Services\ProductSimilarity\DescriptionNormalizer;
use App\Services\ProductSimilarity\ProductSimilarityFinder;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Form;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;
use Tapp\FilamentMailLog\Models\MailLog;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Por petición: el catálogo cargado se reutiliza entre los campos del
        // formulario, pero no sobrevive a la petición bajo Octane. Para sumar
        // un buscador (Meilisearch) basta con agregar otra fuente a la lista.
        $this->app->scoped(ProductSimilarityFinder::class, fn (): ProductSimilarityFinder => new ProductSimilarityFinder(
            new DescriptionNormalizer,
            [new CompanyCatalogCandidateSource],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Registrar Observer para PurchaseOrder
        PurchaseOrder::observe(PurchaseOrderObserver::class);

        // Al dar de baja a un usuario se le retiran todos sus roles
        User::observe(UserObserver::class);

        // Sin validación nativa del navegador: si un campo inválido (un decimal en
        // un número entero, una fecha a medias) queda en un tab inactivo, Chrome no
        // puede enfocarlo y bloquea el envío en silencio ("An invalid form control
        // is not focusable"). Filament ya valida las mismas reglas en el servidor
        // y abre el tab donde está el error.
        Form::configureUsing(fn (Form $form): Form => $form->extraAttributes(['novalidate' => true], merge: true));

        // El navegador conoce el mismo límite que el servidor: FilePond rechaza el
        // archivo antes de enviarlo con "El archivo es demasiado grande · El tamaño
        // máximo del archivo es 10 MB". Sin él, el archivo viajaba al servidor y
        // Livewire respondía "Subir data.supports.<uuid> ha fallado".
        FileUpload::configureUsing(fn (FileUpload $upload): FileUpload => $upload->maxSize($this->maxUploadKilobytes()));

        // La lista nativa del <select> la dibuja Chrome fuera de la página y en
        // algunos equipos sale completamente en blanco (fondo y texto), sobre todo
        // con el sidebar oculto. La lista de Filament se dibuja dentro de la página
        // con los estilos del tema, igual que en los selects con buscador.
        Select::configureUsing(fn (Select $select): Select => $select->native(false));

        Gate::define('viewLogViewer', function (?User $user) {

            return $user->hasRole('super_admin');
        });

        Gate::define('see-sent-emails', function (User $user) {

            return $user->hasRole('super_admin');
        });

        Gate::define('audit', function (User $user) {
            return $user->hasRole('super_admin');
        });

        Gate::policy(MailLog::class, MailLogPolicy::class);

        // Lo que revisa la página de Salud cada minuto (ver routes/console.php).
        // El de tareas programadas falla si el cron de `schedule:run` dejó de
        // correr, que es de lo que dependen el recordatorio diario y
        // flow-health. El de disco usa `df`, que en Windows no existe.
        Health::checks([
            ScheduleCheck::new()->label('Tareas programadas'),
            DatabaseCheck::new()->label('Base de datos'),
            CacheCheck::new()->label('Cache'),
            UsedDiskSpaceCheck::new()->label('Espacio en disco')->unless(PHP_OS_FAMILY === 'Windows'),
        ]);
        // Mail::alwaysTo('ahernandezm@gptservices.com');
        // if ($this->app->environment('local')) {
        //     Mail::alwaysTo('ahernandezm@gptservices.com');
        // }
        // FilamentView::registerRenderHook(
        //     PanelsRenderHook::USER_MENU_BEFORE  ,
        //     fn (): View => view('hooks.topbar-menu'),
        // );
        // FilamentView::registerRenderHook(
        //     PanelsRenderHook::BODY_START,
        //     fn (): View => view('hooks.impersonation-banner'),
        // );
    }

    /**
     * Tamaño máximo en KB que el servidor acepta por archivo: el menor entre la
     * regla de subida temporal de Livewire, los límites de PHP y el de Media
     * Library. Se redondea a MB completos porque FilePond muestra el límite en
     * base 1000 y 10240 KB aparecería como "10.2 MB".
     */
    protected function maxUploadKilobytes(): ?int
    {
        $livewireMaxRule = collect(FileUploadConfiguration::rules())
            ->first(fn (mixed $rule): bool => is_string($rule) && str_starts_with($rule, 'max:'));

        $kilobytes = (int) collect([
            $livewireMaxRule ? (int) Str::after($livewireMaxRule, 'max:') : null,
            ini_parse_quantity(ini_get('upload_max_filesize')) / 1024,
            ini_parse_quantity(ini_get('post_max_size')) / 1024,
            config('media-library.max_file_size') / 1024,
        ])->filter()->min();

        if ($kilobytes >= 1000) {
            return intdiv($kilobytes, 1000) * 1000;
        }

        return $kilobytes ?: null;
    }
}
