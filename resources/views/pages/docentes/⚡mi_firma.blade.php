<?php

use App\Services\FirmaDocenteService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Mi Firma Electrónica')] class extends Component
{
    public bool $moduloActivo = false;

    public ?string $visibleHasta = null;

    public bool $esAdmin = false;

    public int $previewVersion = 0;

    public function mount(): void
    {
        $user = Auth::user();

        if (! $user || ! $user->hasRole(['docente', 'directivo', 'administrador', 'superadmin'])) {
            abort(403, 'No tienes permiso para acceder a esta sección.');
        }

        $school = $user->currentSchool;
        $this->esAdmin = $user->hasRole(['administrador', 'superadmin']);
        $this->moduloActivo = $school ? $school->firmaDocentesHabilitada() : false;
        $this->visibleHasta = $school?->firmaDocentesHasta();
        $this->previewVersion = $user->firma_actualizada_at?->timestamp ?? time();
    }

    #[Computed]
    public function tieneFirma(): bool
    {
        return Auth::user()->tieneFirma();
    }

    #[Computed]
    public function ultimaActualizacion(): ?string
    {
        $fecha = Auth::user()->firma_actualizada_at;

        return $fecha ? $fecha->setTimezone('America/Santiago')->format('d/m/Y H:i \h\r\s') : null;
    }

    public function guardarFirma(string $dataUrl, FirmaDocenteService $service): void
    {
        $user = Auth::user();
        $school = $user->currentSchool;
        $activo = $school ? $school->firmaDocentesHabilitada() : false;

        if (! $activo && ! $user->hasRole(['administrador', 'superadmin'])) {
            Flux::toast(
                heading: 'Módulo desactivado',
                text: 'El período para registrar o actualizar firmas no se encuentra activo.',
                variant: 'danger'
            );

            return;
        }

        try {
            $service->guardarDesdeDataUrl($user, $dataUrl);
            $user->refresh();
            $this->previewVersion = $user->firma_actualizada_at?->timestamp ?? time();
            unset($this->tieneFirma, $this->ultimaActualizacion);

            Flux::toast(
                heading: 'Firma guardada',
                text: 'Tu firma electrónica fue registrada correctamente en formato PNG sin fondo (500×400 px).',
                variant: 'success'
            );
        } catch (\InvalidArgumentException $e) {
            Flux::toast(
                heading: 'No se pudo guardar',
                text: $e->getMessage(),
                variant: 'warning'
            );
        } catch (\Throwable) {
            Flux::toast(
                heading: 'Error inesperado',
                text: 'Ocurrió un problema al procesar la firma. Intenta nuevamente.',
                variant: 'danger'
            );
        }
    }
}; ?>

<div class="max-w-4xl mx-auto w-full pb-12 space-y-5 sm:space-y-6">
    <x-header
        :titulo="__('Mi Firma Electrónica')"
        :subtitulo="__('Registra o actualiza tu firma manuscrita digital para los documentos institucionales.')"
        icono="pencil-square"
    />

    @if (! $moduloActivo && ! $esAdmin)
        <div class="rounded-2xl border border-amber-200 dark:border-amber-800/60 bg-amber-50/70 dark:bg-amber-950/20 p-6 sm:p-8 text-center space-y-3">
            <div class="inline-flex items-center justify-center size-12 rounded-xl bg-amber-100 dark:bg-amber-900/50 text-amber-700 dark:text-amber-300">
                <flux:icon.lock-closed class="size-6" />
            </div>
            <h2 class="text-lg font-bold text-zinc-900 dark:text-zinc-100">
                Período de registro no disponible
            </h2>
            <p class="text-sm text-zinc-600 dark:text-zinc-400 max-w-md mx-auto">
                El módulo para registrar o actualizar firmas docentes se encuentra temporalmente desactivado. Comunícate con Administración si necesitas actualizar tu firma.
            </p>
        </div>
    @else
        @if (! $moduloActivo && $esAdmin)
            <div class="rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30 p-3.5 sm:p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-sm text-amber-900 dark:text-amber-200">
                <div class="flex items-start sm:items-center gap-2.5">
                    <flux:icon.information-circle class="size-5 shrink-0 text-amber-600 dark:text-amber-400 mt-0.5 sm:mt-0" />
                    <span>
                        <strong>Vista de administrador:</strong> este módulo está actualmente desactivado para docentes y directivos.
                    </span>
                </div>
                <flux:button size="sm" variant="ghost" :href="route('admin.firmas_docentes')" wire:navigate class="self-end sm:self-auto">
                    Administrar firmas
                </flux:button>
            </div>
        @elseif ($visibleHasta)
            <div class="rounded-xl border border-blue-200 dark:border-blue-800/60 bg-blue-50/70 dark:bg-blue-950/30 p-3.5 sm:p-4 flex items-center gap-3 text-sm text-blue-900 dark:text-blue-200">
                <flux:icon.calendar-days class="size-5 shrink-0 text-blue-600 dark:text-blue-400" />
                <span>
                    Este módulo estará disponible hasta el <strong>{{ \Illuminate\Support\Carbon::parse($visibleHasta)->format('d/m/Y') }}</strong>.
                </span>
            </div>
        @endif

        <div class="grid grid-cols-1 lg:grid-cols-5 gap-5 sm:gap-6">
            {{-- Lienzo interactivo (primero en móvil para firmar sin hacer scroll) --}}
            <div
                x-data="{
                    canvas: null,
                    ctx: null,
                    isDrawing: false,
                    strokes: [],
                    currentStroke: null,
                    strokeWidth: 3.5,
                    strokeColor: '#000000',
                    saving: false,
                    dpr: 1,
                    cssW: 500,
                    cssH: 400,
                    init() {
                        this.$nextTick(() => {
                            this.setupCanvas(false);
                            window.addEventListener('resize', () => this.handleResize());
                        });
                    },
                    setupCanvas(preserveStrokes = true) {
                        this.canvas = this.$refs.canvas;
                        if (!this.canvas) return;

                        const prevW = this.cssW;
                        const prevH = this.cssH;

                        this.dpr = Math.max(window.devicePixelRatio || 1, 2);
                        const rect = this.canvas.getBoundingClientRect();
                        const newW = rect.width > 0 ? Math.round(rect.width) : 500;
                        const newH = rect.height > 0 ? Math.round(rect.height) : Math.round(newW * 0.8);

                        if (preserveStrokes && prevW > 0 && prevH > 0 && (prevW !== newW || prevH !== newH)) {
                            const scaleX = newW / prevW;
                            const scaleY = newH / prevH;
                            for (const stroke of this.strokes) {
                                stroke.points = stroke.points.map((pt) => ({
                                    x: pt.x * scaleX,
                                    y: pt.y * scaleY,
                                }));
                            }
                        }

                        this.cssW = newW;
                        this.cssH = newH;
                        this.canvas.width = Math.round(newW * this.dpr);
                        this.canvas.height = Math.round(newH * this.dpr);

                        this.ctx = this.canvas.getContext('2d');
                        this.ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
                        this.redraw();
                    },
                    handleResize() {
                        if (!this.canvas) return;
                        const rect = this.canvas.getBoundingClientRect();
                        if (rect.width <= 0) return;

                        // En móvil el scroll oculta/muestra la barra de direcciones cambiando solo el alto;
                        // solo reconfiguramos cuando cambia el ancho real del lienzo.
                        if (Math.abs(Math.round(rect.width) - this.cssW) > 4) {
                            this.setupCanvas(true);
                        }
                    },
                    getPos(e) {
                        const rect = this.canvas.getBoundingClientRect();
                        return {
                            x: e.clientX - rect.left,
                            y: e.clientY - rect.top,
                        };
                    },
                    onPointerDown(e) {
                        if (e.button !== undefined && e.button !== 0 && e.pointerType === 'mouse') return;
                        e.preventDefault();
                        if (this.canvas.setPointerCapture) {
                            try { this.canvas.setPointerCapture(e.pointerId); } catch (err) {}
                        }
                        this.isDrawing = true;
                        const pos = this.getPos(e);
                        this.currentStroke = {
                            points: [pos],
                        };
                        this.strokes.push(this.currentStroke);
                        this.drawDot(pos);
                    },
                    onPointerMove(e) {
                        if (!this.isDrawing || !this.currentStroke) return;
                        e.preventDefault();
                        const pos = this.getPos(e);
                        const pts = this.currentStroke.points;
                        const last = pts[pts.length - 1];
                        const dx = pos.x - last.x;
                        const dy = pos.y - last.y;
                        if ((dx * dx + dy * dy) < 1.5) return;

                        pts.push(pos);
                        this.redraw();
                    },
                    onPointerUp(e) {
                        if (!this.isDrawing) return;
                        this.isDrawing = false;
                        this.currentStroke = null;
                        if (e.pointerId !== undefined && this.canvas.releasePointerCapture) {
                            try { this.canvas.releasePointerCapture(e.pointerId); } catch (err) {}
                        }
                    },
                    drawDot(pt) {
                        this.ctx.save();
                        this.ctx.fillStyle = this.strokeColor;
                        this.ctx.beginPath();
                        this.ctx.arc(pt.x, pt.y, this.strokeWidth / 2, 0, Math.PI * 2);
                        this.ctx.fill();
                        this.ctx.restore();
                    },
                    redraw() {
                        if (!this.ctx || !this.canvas) return;
                        this.ctx.save();
                        this.ctx.setTransform(1, 0, 0, 1, 0, 0);
                        this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
                        this.ctx.restore();

                        for (const stroke of this.strokes) {
                            const pts = stroke.points;
                            if (pts.length === 0) continue;
                            if (pts.length === 1) {
                                this.drawDot(pts[0]);
                                continue;
                            }

                            this.ctx.save();
                            this.ctx.strokeStyle = this.strokeColor;
                            this.ctx.lineWidth = this.strokeWidth;
                            this.ctx.lineCap = 'round';
                            this.ctx.lineJoin = 'round';
                            this.ctx.beginPath();
                            this.ctx.moveTo(pts[0].x, pts[0].y);

                            for (let i = 1; i < pts.length - 1; i++) {
                                const midX = (pts[i].x + pts[i + 1].x) / 2;
                                const midY = (pts[i].y + pts[i + 1].y) / 2;
                                this.ctx.quadraticCurveTo(pts[i].x, pts[i].y, midX, midY);
                            }

                            const last = pts[pts.length - 1];
                            this.ctx.lineTo(last.x, last.y);
                            this.ctx.stroke();
                            this.ctx.restore();
                        }
                    },
                    undo() {
                        if (this.strokes.length === 0) return;
                        this.strokes.pop();
                        this.redraw();
                    },
                    clear() {
                        this.strokes = [];
                        this.currentStroke = null;
                        this.redraw();
                    },
                    async submit() {
                        if (this.strokes.length === 0 || this.saving) return;
                        this.saving = true;
                        try {
                            const dataUrl = this.canvas.toDataURL('image/png');
                            await $wire.guardarFirma(dataUrl);
                            this.clear();
                        } finally {
                            this.saving = false;
                        }
                    }
                }"
                wire:ignore
                class="order-1 lg:order-2 lg:col-span-3 rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 p-4 sm:p-6 space-y-4 shadow-sm"
            >
                <div class="space-y-1">
                    <h3 class="text-base font-bold text-zinc-900 dark:text-zinc-100">
                        {{ $this->tieneFirma ? 'Actualizar Firma' : 'Dibujar Nueva Firma' }}
                    </h3>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        Dibuja tu firma con el dedo o mouse dentro del recuadro (tinta negra, sin fondo).
                    </p>
                </div>

                {{-- Área de dibujo 5:4 (canvas bitmap es 100% transparente) --}}
                <div class="relative rounded-xl border-2 border-dashed border-zinc-300 dark:border-zinc-700 bg-white overflow-hidden touch-none select-none overscroll-contain">
                    <canvas
                        x-ref="canvas"
                        @pointerdown="onPointerDown($event)"
                        @pointermove="onPointerMove($event)"
                        @pointerup="onPointerUp($event)"
                        @pointercancel="onPointerUp($event)"
                        class="w-full aspect-[5/4] max-h-[340px] touch-none select-none cursor-crosshair block"
                    ></canvas>

                    <div
                        x-show="strokes.length === 0"
                        class="absolute inset-0 flex flex-col items-center justify-center pointer-events-none text-zinc-400 gap-1.5 select-none px-4 text-center"
                    >
                        <flux:icon.pencil-square class="size-7 opacity-40" />
                        <span class="text-xs font-medium">Dibuja tu firma aquí</span>
                    </div>

                    {{-- Línea guía visual (no se guarda en el PNG) --}}
                    <div class="pointer-events-none absolute inset-x-8 sm:inset-x-10 bottom-10 sm:bottom-12 border-b border-zinc-200/80"></div>
                </div>

                <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-3 pt-1">
                    <div class="grid grid-cols-2 sm:flex items-center gap-2">
                        <flux:button
                            type="button"
                            size="sm"
                            variant="outline"
                            icon="arrow-uturn-left"
                            @click="undo()"
                            x-bind:disabled="strokes.length === 0 || saving"
                            class="w-full sm:w-auto"
                        >
                            Deshacer
                        </flux:button>
                        <flux:button
                            type="button"
                            size="sm"
                            variant="outline"
                            icon="trash"
                            @click="clear()"
                            x-bind:disabled="strokes.length === 0 || saving"
                            class="w-full sm:w-auto"
                        >
                            Limpiar
                        </flux:button>
                    </div>

                    <flux:button
                        type="button"
                        variant="primary"
                        icon="check"
                        class="w-full sm:w-auto bg-[#00376e] hover:bg-blue-800 text-white"
                        @click="submit()"
                        x-bind:disabled="strokes.length === 0 || saving"
                    >
                        <span x-show="!saving">Guardar Firma</span>
                        <span x-show="saving" x-cloak>Guardando...</span>
                    </flux:button>
                </div>
            </div>

            {{-- Firma actual (debajo en móvil, a la izquierda en escritorio) --}}
            <div class="order-2 lg:order-1 lg:col-span-2 rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 p-4 sm:p-6 flex flex-col justify-between space-y-4 shadow-sm">
                <div class="space-y-3">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-bold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                            Firma Registrada
                        </h3>
                        @if ($this->tieneFirma)
                            <flux:badge color="emerald" size="sm">Registrada</flux:badge>
                        @else
                            <flux:badge color="amber" size="sm">Pendiente</flux:badge>
                        @endif
                    </div>

                    @if ($this->tieneFirma)
                        <div
                            class="aspect-[5/4] w-full max-w-[280px] mx-auto rounded-xl border border-zinc-200 dark:border-zinc-700 flex items-center justify-center p-3 overflow-hidden"
                            style="background-image: linear-gradient(45deg, #f4f4f5 25%, transparent 25%), linear-gradient(-45deg, #f4f4f5 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #f4f4f5 75%), linear-gradient(-45deg, transparent 75%, #f4f4f5 75%); background-size: 16px 16px; background-position: 0 0, 0 8px, 8px -8px, -8px 0px; background-color: #ffffff;"
                        >
                            <img
                                src="{{ route('docentes.mi_firma.ver', ['v' => $previewVersion]) }}"
                                alt="Mi firma electrónica"
                                class="w-full h-full object-contain"
                            >
                        </div>

                        <div class="text-center space-y-1">
                            <p class="text-xs font-medium text-zinc-700 dark:text-zinc-300">
                                {{ auth()->user()->nombreCompleto() }}
                            </p>
                            @if ($this->ultimaActualizacion)
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                    Actualizada: {{ $this->ultimaActualizacion }}
                                </p>
                            @endif
                            <p class="text-[11px] text-zinc-400">
                                PNG transparente · 500 × 400 px
                            </p>
                        </div>
                    @else
                        <div class="aspect-[5/4] w-full max-w-[280px] mx-auto rounded-xl border-2 border-dashed border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-950/40 flex flex-col items-center justify-center p-6 text-center space-y-2">
                            <flux:icon.pencil class="size-8 text-zinc-300 dark:text-zinc-600" />
                            <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">
                                Aún no has registrado tu firma electrónica.
                            </p>
                        </div>
                    @endif
                </div>

                <div class="rounded-xl bg-zinc-50 dark:bg-zinc-800/50 border border-zinc-200/70 dark:border-zinc-700/60 p-3 text-xs text-zinc-600 dark:text-zinc-400 space-y-1">
                    <p class="font-semibold text-zinc-700 dark:text-zinc-300">Recomendaciones:</p>
                    <ul class="list-disc pl-4 space-y-0.5">
                        <li>En celular, puedes girar el teléfono horizontalmente para firmar más cómodo.</li>
                        <li>Se guardará automáticamente sin fondo y centrada.</li>
                        <li>Puedes actualizarla las veces que necesites mientras el módulo esté activo.</li>
                    </ul>
                </div>
            </div>
        </div>
    @endif
</div>
