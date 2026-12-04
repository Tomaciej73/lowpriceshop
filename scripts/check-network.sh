#!/usr/bin/env bash
# Porównanie GET host/kontener. Nie zmienia DNS, firewalla, sieci ani obrazów.
# Kod 0: pomiary wykonano, także gdy docelowy serwer odrzucił połączenie.
# Kod 2: błędne argumenty lub brak wymaganych narzędzi/kontenera.
set -u
set -o pipefail

usage() {
    cat <<'HELP'
Użycie: bash scripts/check-network.sh --service NAZWA [opcje] URL [URL ...]
  --project-dir KATALOG      Domyślnie katalog projektu zawierający ten skrypt.
  --connect-timeout SEKUNDY  Limit DNS/TCP/TLS cURL (domyślnie 5).
  --max-time SEKUNDY         Limit całego GET (domyślnie 15).
  --user-agent TEKST         Ten sam opcjonalny User-Agent obu klientów.
  --ipv4-only               Wykonaj tylko próby IPv4.
  --help                    Pokaż pomoc.

Domyślnie każdy URL jest sprawdzany w trybie auto oraz IPv4, na hoście
i w podanej usłudze Compose. Używany jest pełny GET z weryfikacją TLS,
bez proxy i bez automatycznych przekierowań. Treść, cookies i nagłówki
autoryzacji nie są wypisywane. Nie trzeba przebudowywać obrazu.
HELP
}

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
project_dir=$(dirname -- "$script_dir")
service=''
connect_timeout=5
max_time=15
user_agent=''
ipv4_only=0
urls=()
while (( $# )); do
    case "$1" in
        --service|--project-dir|--connect-timeout|--max-time|--user-agent)
            if (( $# < 2 )); then usage >&2; exit 2; fi
            case "$1" in
                --service) service=$2 ;;
                --project-dir) project_dir=$2 ;;
                --connect-timeout) connect_timeout=$2 ;;
                --max-time) max_time=$2 ;;
                --user-agent) user_agent=$2 ;;
            esac
            shift 2 ;;
        --ipv4-only) ipv4_only=1; shift ;;
        --help|-h) usage; exit 0 ;;
        --) shift; urls+=("$@"); break ;;
        -*) printf 'Nieznana opcja: %s\n' "$1" >&2; exit 2 ;;
        *) urls+=("$1"); shift ;;
    esac
done

if [[ -z "$service" || ${#urls[@]} -eq 0 || ! "$connect_timeout" =~ ^[1-9][0-9]*$ || ! "$max_time" =~ ^[1-9][0-9]*$ ]]; then
    usage >&2
    exit 2
fi
for url in "${urls[@]}"; do
    authority=${url#*://}
    authority=${authority%%/*}
    if [[ ! "$url" =~ ^https?://[^/]+ || "$authority" == *@* || "$url" == *$'\n'* || "$url" == *$'\r'* ]]; then
        printf 'Wymagany jest publiczny URL HTTP/HTTPS bez danych logowania.\n' >&2
        exit 2
    fi
done
for command in curl docker; do
    if ! command -v "$command" >/dev/null 2>&1; then
        printf 'Brak wymaganego polecenia: %s\n' "$command" >&2
        exit 2
    fi
done

compose=(docker compose --project-directory "$project_dir")
container_id=$("${compose[@]}" ps -q "$service") || exit 2
if [[ -z "$container_id" ]]; then
    printf 'Usługa %s nie ma działającego kontenera.\n' "$service" >&2
    exit 2
fi
container=("${compose[@]}" exec -T "$service")
if ! "${container[@]}" sh -c 'command -v curl' >/dev/null; then
    printf 'W usłudze %s nie ma programu curl. Nie instalowano żadnych pakietów.\n' "$service" >&2
    exit 2
fi

printf 'POMIAR HOSTA I USŁUGI %s\n' "$service"
printf 'HOST: '
curl --version | head -n 1
printf 'KONTENER: '
"${container[@]}" curl --version | head -n 1
docker inspect --format 'Sieć: {{.HostConfig.NetworkMode}}{{range $name,$net := .NetworkSettings.Networks}} | {{$name}} IPv4={{$net.IPAddress}} brama={{$net.Gateway}}{{end}}' "$container_id"
if command -v ip >/dev/null 2>&1; then
    printf 'HOST - trasa domyślna i MTU:\n'
    ip route show default
    default_interface=$(ip -o route show default | awk '{for(i=1;i<NF;i++) if($i=="dev") {print $(i+1);exit}}')
    if [[ -n "$default_interface" ]]; then ip -o link show dev "$default_interface"; fi
fi
printf 'KONTENER - MTU interfejsów:\n'
"${container[@]}" sh -c 'for device in /sys/class/net/*; do name=${device##*/}; [ "$name" = lo ] && continue; if [ -r "$device/mtu" ]; then printf "%s MTU=" "$name"; cat "$device/mtu"; fi; done'
printf '\n'

options=(--silent --show-error --noproxy '*' --connect-timeout "$connect_timeout" --max-time "$max_time" --output /dev/null)
if [[ -n "$user_agent" ]]; then options+=(--user-agent "$user_agent"); fi
format='HTTP=%{http_code} IP=%{remote_ip} DNS=%{time_namelookup}s TCP=%{time_connect}s TLS=%{time_appconnect}s FIRST=%{time_starttransfer}s TOTAL=%{time_total}s BYTES=%{size_download} SSL_VERIFY=%{ssl_verify_result}\n'

for url in "${urls[@]}"; do
    display_url=${url%%\?*}
    display_url=${display_url%%\#*}
    printf 'URL: %s\n' "$display_url"
    modes=(auto ipv4)
    if (( ipv4_only )); then modes=(ipv4); fi
    for mode in "${modes[@]}"; do
        family=()
        if [[ "$mode" == ipv4 ]]; then family=(-4); fi
        for location in HOST KONTENER; do
            printf '%s [%s]: ' "$location" "$mode"
            if [[ "$location" == HOST ]]; then
                curl "${options[@]}" "${family[@]}" --write-out "$format" --url "$url"
            else
                "${container[@]}" curl "${options[@]}" "${family[@]}" --write-out "$format" --url "$url"
            fi
            result=$?
            printf 'CURL_EXIT=%s\n' "$result"
        done
    done
    printf '\n'
done
cat <<'KEY'
Odczyt:
  CURL_EXIT=0 i HTTP=200: odpowiedź HTTP otrzymana, treść pobrana.
  HTTP=301/302/307/308: przekierowanie, sprawdź osobno cel Location.
  HTTP=403/429: serwer odpowiedział, ale ograniczył dostęp; to nie brak internetu.
  CURL_EXIT=6: błąd rozwiązywania nazwy; 7: nie zestawiono połączenia TCP.
  CURL_EXIT=28: timeout. TCP=0: przed ukończeniem TCP; TCP>0 i TLS=0
    przy HTTPS: przed ukończeniem TLS; TLS>0 i FIRST=0: brak odpowiedzi HTTP.
  FIRST>0 i CURL_EXIT=28: odpowiedź zaczęła przychodzić, ale transfer nie zakończył się.
  CURL_EXIT=60: nie udało się potwierdzić certyfikatu.
Czasy są skumulowane od początku żądania, a nie czasami pojedynczych faz.
KEY
