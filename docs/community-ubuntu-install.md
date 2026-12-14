# Install aiBlue Community on Ubuntu

[Português](#português) · [Español](#español)

Use Ubuntu Server 24.04 LTS on AMD64. Install Docker Engine and Compose from the [official Docker repository](https://docs.docker.com/engine/install/ubuntu/). Install Python 3 and the OpenSSH client from Ubuntu. Check available disk and memory before loading images. Budget disk for the active and replacement images, an encrypted backup and an isolated restore.

1. Obtain the approved Community runtime package and its detached verification record through the distribution channel. Independently confirm the release signing key fingerprint. Check the archive hash and all detached signatures before extraction.
2. Extract privately into a new directory. Choose an unused Compose project and prepare DNS and HTTPS for the intended origin. Configure a working SMTP service for account verification. Keep PostgreSQL and Redis internal to the installation.
3. From the verified package directory, configure and start the installer. Set the variables in the example to your verified record, independently confirmed fingerprint, HTTPS origin and unique project.

```sh
python3 scripts/configure-community.py \
  --url "$installation_origin" --locale en --project "$compose_project" \
  --record "$verified_record" --fingerprint "$approved_fingerprint"
python3 scripts/communityctl.py install \
  --record "$verified_record" --fingerprint "$approved_fingerprint"
```

4. Open `/install` over HTTPS. Read the ownership proof from the path printed by the installer inside this installation's app container and enter it in the setup form. Verify the first operator's email and enroll MFA. Keep the terminal open until the installer completes the runtime handoff.
5. After setup, verify `/up`, `/ready`, authenticated access and the installed version in Update Center. If the initial installation was interrupted, use `communityctl.py resume` with the same verified record, fingerprint, directory and project.

Use Update Center only with an approved signed transition for the installed predecessor. Before applying it, preserve the previous package, matching images, PostgreSQL data, private objects, configuration, installer state and matching APP_KEY. Keep the backup key in separate custody and verify an isolated restore first. Retain and verify the inverse transition and the reopening procedure before changing a live installation.

## Português

Use Ubuntu Server 24.04 LTS em AMD64, Docker Engine e Compose da fonte oficial, Python 3 e o cliente OpenSSH. Verifique espaço, memória, DNS, HTTPS e SMTP antes do início.

Obtenha o pacote Community e o registro de verificação pelo canal autorizado. Confirme a impressão digital da chave por um canal independente. Verifique o hash do pacote e as assinaturas destacadas antes de extrair. Escolha um diretório privado e um projeto Compose novo. Use os comandos acima com `--locale pt_BR` para preparar e iniciar.

Abra `/install` em HTTPS. Use a prova de propriedade indicada pelo instalador, confirme o e-mail e configure MFA. Valide `/up`, `/ready`, o acesso autenticado e a versão no Update Center. Se a instalação inicial parar, retome com o mesmo diretório, registro assinado e impressão digital.

Antes de atualizar, valide a transição assinada para a versão instalada. Preserve o pacote e as imagens anteriores, o banco, objetos privados, configurações, estado do instalador e a APP_KEY. Guarde a chave do backup separadamente, restaure em isolamento e confira a transição inversa antes de aplicar.

## Español

Use Ubuntu Server 24.04 LTS en AMD64, Docker Engine y Compose de la fuente oficial, Python 3 y el cliente OpenSSH. Verifique disco, memoria, DNS, HTTPS y SMTP antes de empezar.

Obtenga el paquete Community y el registro de verificación por el canal autorizado. Confirme la huella de la clave por un canal independiente. Verifique el hash del paquete y las firmas separadas antes de extraerlo. Use un directorio privado y un proyecto Compose nuevo. Ejecute los comandos anteriores con `--locale es`.

Abra `/install` mediante HTTPS. Introduzca la prueba de propiedad indicada por el instalador, verifique el correo y configure MFA. Compruebe `/up`, `/ready`, el acceso autenticado y la versión en Update Center. Si la instalación inicial se interrumpe, reanúdela con el mismo directorio, registro firmado y huella.

Antes de actualizar, verifique la transición firmada para la versión instalada. Conserve el paquete anterior, las imágenes, la base de datos, los objetos privados, la configuración, el estado del instalador y la APP_KEY. Mantenga la clave de respaldo separada, restaure en un entorno aislado y verifique la transición inversa antes de aplicar.

## Host operator update procedure

For the browser flow, the host operator provisions a narrow local bridge. Use
the verified target's `community_update_bridge.py` with the sealed installation,
a new private host state directory, the independently pinned public key and
fingerprint, and a trusted HTTPS channel or protected local release directory.
The script writes the exact app-only Compose overlay and prints the broker
configuration path. Start `community_update_agent.py <config-path>` as a
dedicated host service with local Compose access. Load the overlay on the next
coordinated app recreation. It mounts only a read-only local socket directory
into the application. The Docker socket and release staging are host-only.

New Community bridges keep the originally installed host service as the
supervisor. Its original command and installation-specific socket stay in place.
For packages staged by the authenticated Download, the host validates the
target worker's signed Python files and supported worker interface before Apply.
Only after a completed transaction and successful reopening does the supervisor
start the new worker from that retained package. Restarting the service reads
the same committed binding. Retain the Download referenced by the installed
release and the original service media. If the worker cannot start or its
custody changes, the original service provides status and the existing
authorized recovery channel. Recovery of the platform continues to require
an eligible original operation. Historical direct media and bridges provisioned
before this feature retain their existing service lifecycle.

For an existing persistent systemd service that directly runs the previous
Community agent with its private bridge configuration, stage adoption once
through the host's existing trusted deployment mechanism. Supply approved
launcher media from the official release channel, independently authenticated
against the installation's existing signing pin before running its code.
Keep both release directories in root-owned durable storage.

```bash
/usr/bin/python3 -E -s -S -B "$launcher_root/scripts/community_update_bridge.py" adopt-systemd \
  --unit "$existing_service" --config "$existing_config" --previous-agent "$previous_agent" \
  --launcher-root "$launcher_root" --record "$launcher_signatures" \
  --source-sha "$approved_source" --manifest-sha256 "$approved_manifest"
```

This installs one named systemd drop-in and reloads the manager. The running
agent stays on its current executable until its next normal service start.
At start the predecessor verifier checks the target files and signature. An
unfinished legacy transaction stays with its original agent and authority.
Once the supervisor has adopted the bridge it owns subsequent recovery and
signed worker handoffs on that installation. Use the same arguments with
`--rollback` from an authenticated copy of the release tool to restore the
original service command for its next start. The retained launcher root
argument still identifies the original drop-in if the target files are lost.

Transient units and custom shell wrappers have no equivalent persistent
entrypoint in this adapter. Their owning host service manager must supply the
first durable signed launcher. A stock legacy panel cannot replace its own
host service through Check or Apply.

Publish a signed `channel.json` with exact source and target SHAs, edition,
architecture, component changes, expected downtime and archive sizes/digest.
Serve the archive at `<archive-sha256>.tar.gz` and its detached target manifest
and compatibility signatures at `<archive-sha256>.manifest.sig` and
`<archive-sha256>.compatibility.sig`. The catalog signature is
`channel.json.sig`. To keep a release discoverable for installations still on its
predecessor, publish the same signed channel bytes and detached signature under
`channel-<from_source>.json` and `channel-<from_source>.json.sig` at the configured
origin. Publish the digest-addressed archive and both detached payload signatures
before making the corresponding channel available. Retain earlier eligible edges
and their payloads when publishing the next edge. Once Distribution has signed the release, prepare the generation in its staging
area with the existing bundle producer:

```sh
python3 scripts/build_community_upgrade_bundle.py stage-signed \
  --archive "$archive" --channel "$channel" --channel-sig "$channel_sig" \
  --manifest-sig "$manifest_sig" --edge-sig "$compatibility_sig" \
  --public-key "$approved_public_key" --fingerprint "$approved_fingerprint" \
  --output "$new_generation" --previous "$previous_generation"
```

Omit `--previous` for the first generation. The command verifies the detached
signatures, package subjects, edges and payload digests. On rotation it checks
that the successor continues the current head, revalidates earlier scoped
channels and links their read-only files on the same filesystem. It exposes
the complete new directory only after verification. Promote this generation
through the authorized origin's atomic release switch. Retain its predecessor
for recovery.

The host refreshes the channel every 15 minutes. The
application exposes download and apply separately under Settings → Updates.
Applying requires an installation operator, confirmed MFA, recent password
confirmation and explicit approval of the shown update.

The journal preserves the staged package, actor and progress. Keep the prior
package and state directory intact. For an interrupted apply, stop only the host
update agent and run the same verified agent with the same configuration and
`--resume`. A migration interrupted without a confirmed result stays blocked
until the operator has reconciled it. Use `--migration-reconciled` only after
reviewing the database ledger. The prior images alone are not a recovery plan
for an incompatible schema. Recover the matching verified database, private
files and host configuration together while writes remain closed, before any
external activity resumes.

This host adapter targets the Community Compose topology. The Full pilot uses
a separate descriptor and needs its own tested service switch, ingress and
queue drain, and coordinated recovery before apply can be enabled there.
