<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-[10px] font-semibold uppercase tracking-[0.18em] text-eneam-700">Bibliothèque</p>
            <h1 class="text-base font-semibold text-slate-900">Ajouter un ancien mémoire</h1>
            <p class="text-xs text-slate-500">Enregistrez une notice du fonds historique et joignez le PDF, s’il est disponible.</p>
        </div>
    </x-slot>

    <div class="mx-auto max-w-3xl">
        <form method="POST" action="{{ route('archives.store') }}" enctype="multipart/form-data"
              class="space-y-6 rounded-2xl bg-white p-5 shadow-soft ring-1 ring-slate-200/70 sm:p-7">
            @csrf

            <div class="rounded-xl border border-eneam-100 bg-eneam-50/60 p-4 text-sm leading-relaxed text-eneam-900">
                Vous pouvez joindre un PDF existant ou scanner le mémoire avec le logiciel du scanner, l’enregistrer en PDF, puis le téléverser ici. Sans PDF, la notice sera conservée « À numériser » et ne sera pas consultable avant son ajout.
            </div>

            <div>
                <x-input-label for="titre" value="Titre du mémoire" />
                <x-text-input id="titre" name="titre" type="text" class="mt-1.5 block w-full"
                              :value="old('titre')" required maxlength="255" />
                <x-input-error :messages="$errors->get('titre')" class="mt-2" />
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <x-input-label for="auteur_nom" value="Auteur(s)" />
                    <x-text-input id="auteur_nom" name="auteur_nom" type="text" class="mt-1.5 block w-full"
                                  :value="old('auteur_nom')" maxlength="255"
                                  placeholder="Séparez les co-auteurs par un point-virgule" />
                    <x-input-error :messages="$errors->get('auteur_nom')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="cote" value="Cote (facultative)" />
                    <x-text-input id="cote" name="cote" type="text" class="mt-1.5 block w-full"
                                  :value="old('cote')" maxlength="100"
                                  placeholder="Ex. INFO-2014-001" />
                    <x-input-error :messages="$errors->get('cote')" class="mt-2" />
                </div>
            </div>

            <div class="grid gap-5 sm:grid-cols-3">
                <div>
                    <x-input-label for="filiere_id" value="Filière" />
                    <select id="filiere_id" name="filiere_id" required class="eneam-input mt-1.5">
                        <option value="">Choisir une filière</option>
                        @foreach ($filieres as $filiere)
                            <option value="{{ $filiere->id }}" @selected((string) old('filiere_id') === (string) $filiere->id)>
                                {{ $filiere->nom }}
                            </option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('filiere_id')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="annee_id" value="Année académique" />
                    <select id="annee_id" name="annee_id" required class="eneam-input mt-1.5">
                        <option value="">Choisir une année</option>
                        @foreach ($annees as $annee)
                            <option value="{{ $annee->id }}" @selected((string) old('annee_id') === (string) $annee->id)>
                                {{ $annee->libelle }}
                            </option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('annee_id')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="type_diplome" value="Diplôme (facultatif)" />
                    <x-text-input id="type_diplome" name="type_diplome" type="text" class="mt-1.5 block w-full"
                                  :value="old('type_diplome')" maxlength="50"
                                  placeholder="Licence, DECOGEF…" />
                    <x-input-error :messages="$errors->get('type_diplome')" class="mt-2" />
                </div>
            </div>

            @if ($annees->isEmpty())
                <p class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                    Aucune année académique n’est enregistrée. Demandez à l’administration de créer les anciennes années avant de poursuivre.
                </p>
            @endif

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <x-input-label for="date_soutenance" value="Date de soutenance (facultative)" />
                    <input id="date_soutenance" name="date_soutenance" type="date" value="{{ old('date_soutenance') }}"
                           class="eneam-input mt-1.5">
                    <x-input-error :messages="$errors->get('date_soutenance')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="date_embargo" value="Fin d’embargo (facultative)" />
                    <input id="date_embargo" name="date_embargo" type="date" value="{{ old('date_embargo') }}"
                           class="eneam-input mt-1.5">
                    <p class="mt-1.5 text-xs leading-relaxed text-slate-500">
                        L’embargo est une période pendant laquelle le PDF reste inaccessible aux lecteurs. Indiquez le dernier jour de cette restriction; après cette date, l’accès dépendra toujours du niveau de confidentialité choisi. Laissez vide si aucun embargo n’est prévu.
                    </p>
                    <x-input-error :messages="$errors->get('date_embargo')" class="mt-2" />
                </div>
            </div>

            <div>
                <x-input-label for="resume" value="Résumé (facultatif)" />
                <textarea id="resume" name="resume" rows="4" maxlength="10000"
                          class="eneam-input mt-1.5">{{ old('resume') }}</textarea>
                <x-input-error :messages="$errors->get('resume')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="mots_cles" value="Mots-clés (facultatif)" />
                <x-text-input id="mots_cles" name="mots_cles" type="text" class="mt-1.5 block w-full"
                              :value="old('mots_cles')" maxlength="1000" />
                <x-input-error :messages="$errors->get('mots_cles')" class="mt-2" />
            </div>

            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <x-input-label for="confidentialite" value="Niveau d’accès" />
                    <select id="confidentialite" name="confidentialite" required class="eneam-input mt-1.5">
                        <option value="restreint" @selected(old('confidentialite', 'restreint') === 'restreint')>Restreint</option>
                        <option value="interne" @selected(old('confidentialite') === 'interne')>Interne ENEAM</option>
                        <option value="public" @selected(old('confidentialite') === 'public')>Public</option>
                    </select>
                    <x-input-error :messages="$errors->get('confidentialite')" class="mt-2" />
                </div>
                <label for="telechargement_autorise" class="mt-7 inline-flex items-start gap-2.5 text-sm text-slate-600">
                    <input id="telechargement_autorise" name="telechargement_autorise" type="checkbox" value="1"
                           @checked(old('telechargement_autorise'))
                           class="mt-0.5 rounded border-slate-300 text-eneam-700 shadow-sm focus:ring-eneam-600">
                    <span>Autoriser le téléchargement du PDF après validation</span>
                </label>
            </div>

            <div>
                <x-input-label for="fichier_pdf" value="PDF du mémoire (facultatif)" />
                <input id="fichier_pdf" name="fichier_pdf" type="file" accept="application/pdf,.pdf"
                       class="mt-1.5 block w-full rounded-xl border border-slate-300 bg-white text-sm text-slate-700 file:mr-4 file:rounded-l-xl file:border-0 file:bg-slate-100 file:px-4 file:py-2.5 file:text-sm file:font-semibold file:text-slate-700 hover:file:bg-slate-200">
                <p class="mt-1.5 text-xs text-slate-500">PDF multipage, 40 Mo maximum. Un PDF généré par le scanner convient également.</p>
                <x-input-error :messages="$errors->get('fichier_pdf')" class="mt-2" />
            </div>

            <label for="droits_verifies" class="flex items-start gap-2.5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm leading-relaxed text-slate-700">
                <input id="droits_verifies" name="droits_verifies" type="checkbox" value="1" required
                       @checked(old('droits_verifies'))
                       class="mt-0.5 rounded border-slate-300 text-eneam-700 shadow-sm focus:ring-eneam-600">
                <span>Je confirme avoir vérifié l’exactitude de la notice et le niveau d’accès autorisé.</span>
            </label>
            <x-input-error :messages="$errors->get('droits_verifies')" />

            <div class="flex flex-wrap justify-end gap-3 border-t border-slate-100 pt-5">
                <a href="{{ route('archives.index') }}"
                   class="inline-flex items-center rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Annuler
                </a>
                <button type="submit" @disabled($annees->isEmpty() || $filieres->isEmpty())
                        class="inline-flex items-center rounded-xl bg-eneam-800 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-eneam-900 disabled:cursor-not-allowed disabled:opacity-50">
                    Enregistrer l’ancien mémoire
                </button>
            </div>
        </form>
    </div>
</x-app-layout>
