<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-[10px] font-semibold uppercase tracking-[0.18em] text-eneam-700">Bibliothèque</p>
            <h1 class="text-base font-semibold text-slate-900">Joindre le PDF numérisé</h1>
            <p class="text-xs text-slate-500">Le document sera examiné avant d’être proposé au catalogue.</p>
        </div>
    </x-slot>

    <div class="mx-auto max-w-2xl">
        <form method="POST" action="{{ route('archives.document', $memoire) }}" enctype="multipart/form-data"
              class="space-y-6 rounded-2xl bg-white p-5 shadow-soft ring-1 ring-slate-200/70 sm:p-7">
            @csrf
            @method('PUT')

            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                <x-status-badge statut="a_numeriser" />
                <h2 class="mt-3 text-base font-semibold text-slate-900">{{ $memoire->titre }}</h2>
                <p class="mt-1 text-sm text-slate-600">
                    {{ $memoire->auteur_nom ?? 'Auteur non renseigné' }} ·
                    {{ $memoire->filiere?->nom ?? 'Filière non renseignée' }} ·
                    {{ $memoire->annee?->libelle ?? 'Année non renseignée' }}
                </p>
                <p class="mt-3 text-xs leading-relaxed text-amber-900">
                    Cette notice restera non consultable jusqu’à l’ajout et à la validation du PDF.
                </p>
            </div>

            <div>
                <x-input-label for="fichier_pdf" value="PDF multipage numérisé" />
                <input id="fichier_pdf" name="fichier_pdf" type="file" accept="application/pdf,.pdf" required
                       class="mt-1.5 block w-full rounded-xl border border-slate-300 bg-white text-sm text-slate-700 file:mr-4 file:rounded-l-xl file:border-0 file:bg-slate-100 file:px-4 file:py-2.5 file:text-sm file:font-semibold file:text-slate-700 hover:file:bg-slate-200">
                <p class="mt-1.5 text-xs text-slate-500">Vous pouvez joindre un PDF existant ou celui produit par le scanner. 40 Mo maximum.</p>
                <x-input-error :messages="$errors->get('fichier_pdf')" class="mt-2" />
            </div>

            <label for="droits_verifies" class="flex items-start gap-2.5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm leading-relaxed text-slate-700">
                <input id="droits_verifies" name="droits_verifies" type="checkbox" value="1" required
                       @checked(old('droits_verifies'))
                       class="mt-0.5 rounded border-slate-300 text-eneam-700 shadow-sm focus:ring-eneam-600">
                <span>Je confirme avoir vérifié le document et son niveau d’accès.</span>
            </label>
            <x-input-error :messages="$errors->get('droits_verifies')" />

            <div class="flex justify-end gap-3 border-t border-slate-100 pt-5">
                <a href="{{ route('archives.index') }}"
                   class="inline-flex items-center rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Annuler
                </a>
                <button type="submit"
                        class="inline-flex items-center rounded-xl bg-eneam-800 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-eneam-900">
                    Ajouter le PDF à la vérification
                </button>
            </div>
        </form>
    </div>
</x-app-layout>
