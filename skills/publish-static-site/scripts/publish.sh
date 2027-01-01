#!/usr/bin/env bash
set -euo pipefail

readonly EXIT_PATH_ISSUE=2
readonly EXIT_SMOKE_FAILED=3
readonly EXIT_CONFLICT=49

CLEANUP_TMP_DIRS=()

cleanup_all() {
  local d
  if [ "${#CLEANUP_TMP_DIRS[@]}" -gt 0 ]; then
    for d in "${CLEANUP_TMP_DIRS[@]}"; do
      if [ -n "$d" ] && [ -e "$d" ]; then
        rm -rf "$d"
      fi
    done
  fi
}

trap cleanup_all EXIT

create_temp_dir() {
  local _var_name="$1"
  local _d
  _d="$(mktemp -d)"
  CLEANUP_TMP_DIRS+=("$_d")
  printf -v "$_var_name" '%s' "$_d"
}

write_curl_auth_config() {
  local cfg="$1"
  local creds="${AISS_USERNAME}:${AISS_APP_PASSWORD}"
  local escaped="${creds//\\/\\\\}"
  escaped="${escaped//\"/\\\"}"
  (
    umask 077
    printf 'user = "%s"\n' "$escaped" > "$cfg"
  )
  chmod 600 "$cfg"
}

usage() {
  cat <<'EOF' >&2
Usage:
  publish.sh check-paths <path> [--json] [--no-auto-dist]
  publish.sh package <path> --out <file> [--no-auto-dist]
  publish.sh publish <path> [--title T] [--slug S] [--excerpt E] [--visibility publish|private] [--on-conflict error|rename|overwrite] [--skip-smoke] [--skip-path-check] [--smoke-url URL] [--no-auto-dist]
  publish.sh update --post-id <id> [path] [--title T] [--slug S] [--excerpt E] [--visibility publish|private] [--skip-smoke] [--skip-path-check] [--smoke-url URL] [--no-auto-dist]
  publish.sh list [--slug S]
  publish.sh delete --post-id <id> [--force]
EOF
}

require_cmd() {
  if ! command -v "$1" >/dev/null 2>&1; then
    echo "Error: required command '$1' is not installed." >&2
    exit 1
  fi
}

trim_ws() {
  local val="$1"
  val="${val#"${val%%[![:space:]]*}"}"
  val="${val%"${val##*[![:space:]]}"}"
  printf '%s' "$val"
}

strip_matching_quotes() {
  local val="$1"
  local len="${#val}"
  if [ "$len" -ge 2 ]; then
    local first="${val:0:1}"
    local last="${val:$((len - 1)):1}"
    if { [ "$first" = '"' ] && [ "$last" = '"' ]; } || { [ "$first" = "'" ] && [ "$last" = "'" ]; }; then
      val="${val:1:$((len - 2))}"
    fi
  fi
  printf '%s' "$val"
}

check_credentials_permissions() {
  local cred_file="$1"
  local perms=""
  if perms="$(stat -f '%Lp' "$cred_file" 2>/dev/null)"; then
    :
  elif perms="$(stat -c '%a' "$cred_file" 2>/dev/null)"; then
    :
  fi
  if [ -n "$perms" ] && [ "$perms" != "600" ] && [ "$perms" != "400" ]; then
    echo "Warning: credentials file '$cred_file' has permissions $perms; recommended: chmod 600 '$cred_file'" >&2
  fi
}

load_credentials() {
  local cred_file="${AISS_CREDENTIALS_FILE:-${HOME}/.config/aiss/credentials}"

  if [ -f "$cred_file" ]; then
    check_credentials_permissions "$cred_file"
    local line key val
    while IFS= read -r line || [ -n "$line" ]; do
      line="$(trim_ws "$line")"
      case "$line" in
        ""|\#*) continue ;;
      esac
      case "$line" in
        export\ *) line="$(trim_ws "${line#export }")" ;;
      esac
      case "$line" in
        *=*)
          key="$(trim_ws "${line%%=*}")"
          val="$(trim_ws "${line#*=}")"
          val="$(strip_matching_quotes "$val")"
          case "$key" in
            AISS_SITE_URL)
              if [ -z "${AISS_SITE_URL:-}" ]; then AISS_SITE_URL="$val"; fi
              ;;
            AISS_USERNAME)
              if [ -z "${AISS_USERNAME:-}" ]; then AISS_USERNAME="$val"; fi
              ;;
            AISS_APP_PASSWORD)
              if [ -z "${AISS_APP_PASSWORD:-}" ]; then AISS_APP_PASSWORD="$val"; fi
              ;;
          esac
          ;;
      esac
    done < "$cred_file"
  fi

  local missing=""
  if [ -z "${AISS_SITE_URL:-}" ]; then missing="${missing} AISS_SITE_URL"; fi
  if [ -z "${AISS_USERNAME:-}" ]; then missing="${missing} AISS_USERNAME"; fi
  if [ -z "${AISS_APP_PASSWORD:-}" ]; then missing="${missing} AISS_APP_PASSWORD"; fi

  if [ -n "$missing" ]; then
    echo "Error: missing required credentials:${missing}" >&2
    echo "Configure them via environment variables or '${cred_file}' (chmod 600)." >&2
    exit 1
  fi

  AISS_SITE_URL="${AISS_SITE_URL%/}"
}

url_encode() {
  require_cmd jq
  printf '%s' "$1" | jq -sRr @uri
}

cmd_list() {
  local slug=""

  while [ "$#" -gt 0 ]; do
    case "$1" in
      --slug)
        if [ "$#" -lt 2 ]; then
          echo "Error: --slug requires a value" >&2
          exit 1
        fi
        slug="$2"
        shift
        ;;
      -h|--help)
        usage
        exit 0
        ;;
      *)
        echo "Error: unknown argument '$1' for list" >&2
        exit 1
        ;;
    esac
    shift
  done

  require_cmd curl
  load_credentials

  local url="${AISS_SITE_URL}/wp-json/ai-static-sites/v1/sites"
  if [ -n "$slug" ]; then
    url="${url}?slug=$(url_encode "$slug")"
  fi

  local work_dir auth_cfg tmp_body http_code
  create_temp_dir work_dir
  auth_cfg="${work_dir}/curl-auth.cfg"
  tmp_body="${work_dir}/response.json"
  write_curl_auth_config "$auth_cfg"

  http_code="$(curl -sS -K "$auth_cfg" -o "$tmp_body" -w '%{http_code}' "$url")"

  if [ "$http_code" -ge 200 ] && [ "$http_code" -lt 300 ]; then
    cat "$tmp_body"
    return 0
  fi

  echo "Error: list request failed with HTTP ${http_code}" >&2
  cat "$tmp_body" >&2
  return 1
}

require_numeric_post_id() {
  local post_id="$1"
  local cmd_name="$2"
  if [ -z "$post_id" ]; then
    echo "Error: --post-id <id> is required for ${cmd_name}" >&2
    exit 1
  fi
  case "$post_id" in
    *[!0-9]*)
      echo "Error: --post-id must be numeric: ${post_id}" >&2
      exit 1
      ;;
  esac
}

run_smoke_check() {
  local url="$1"
  local smoke_code
  smoke_code="$(curl -sS -L -o /dev/null -w '%{http_code}' "$url" || true)"
  if [ "$smoke_code" != "200" ]; then
    echo "Error: public smoke check failed for ${url} (HTTP ${smoke_code:-000}, expected 200)" >&2
    return "$EXIT_SMOKE_FAILED"
  fi
  return 0
}

handle_site_mutation_response() {
  local action="$1"
  local http_code="$2"
  local resp_file="$3"
  local fallback_visibility="$4"
  local skip_smoke="$5"
  local smoke_url="$6"

  if [ "$http_code" -eq 409 ]; then
    cat "$resp_file"
    return "$EXIT_CONFLICT"
  fi

  if [ "$http_code" -lt 200 ] || [ "$http_code" -ge 300 ]; then
    echo "Error: ${action} request failed with HTTP ${http_code}" >&2
    cat "$resp_file" >&2
    return 1
  fi

  local res_visibility res_public_url
  res_visibility="$(jq -r '.visibility // empty' "$resp_file" 2>/dev/null || true)"
  if [ -z "$res_visibility" ]; then res_visibility="$fallback_visibility"; fi

  if [ "$res_visibility" = "publish" ] && [ "$skip_smoke" -eq 0 ]; then
    res_public_url="$smoke_url"
    if [ -z "$res_public_url" ]; then
      res_public_url="$(jq -r '.public_url // empty' "$resp_file" 2>/dev/null || true)"
    fi
    if [ -n "$res_public_url" ]; then
      if ! run_smoke_check "$res_public_url"; then
        cat "$resp_file"
        return "$EXIT_SMOKE_FAILED"
      fi
    fi
  fi

  cat "$resp_file"
  return 0
}

prepare_upload_package() {
  local target="$1"
  local work_dir="$2"
  local no_auto_dist="$3"
  local skip_path_check="$4"

  if [ "$skip_path_check" -eq 0 ]; then
    local check_rc=0
    local check_out=""
    if [ "$no_auto_dist" -eq 1 ]; then
      check_out="$(cmd_check_paths "$target" --no-auto-dist 2>&1)" || check_rc=$?
    else
      check_out="$(cmd_check_paths "$target" 2>&1)" || check_rc=$?
    fi
    if [ "$check_rc" -eq "$EXIT_PATH_ISSUE" ]; then
      echo "Error: root-relative asset paths detected (may 404 on preview subdomain; see ADR-0002):" >&2
      printf '%s\n' "$check_out" >&2
      echo "Fix them to relative './...' paths or re-run with --skip-path-check." >&2
      exit "$EXIT_PATH_ISSUE"
    elif [ "$check_rc" -ne 0 ]; then
      printf '%s\n' "$check_out" >&2
      exit "$check_rc"
    fi
  fi

  local out_pkg
  if [ -f "$target" ]; then
    out_pkg="${work_dir}/$(basename "$target")"
  else
    out_pkg="${work_dir}/site.zip"
  fi

  if [ "$no_auto_dist" -eq 1 ]; then
    cmd_package "$target" --out "$out_pkg" --no-auto-dist >/dev/null
  else
    cmd_package "$target" --out "$out_pkg" >/dev/null
  fi

  printf '%s' "$out_pkg"
}

cmd_publish() {
  local target=""
  local title=""
  local slug=""
  local excerpt=""
  local visibility="publish"
  local on_conflict="error"
  local skip_smoke=0
  local skip_path_check=0
  local smoke_url=""
  local no_auto_dist=0

  while [ "$#" -gt 0 ]; do
    case "$1" in
      --title)
        title="${2:?--title requires a value}"; shift ;;
      --slug)
        slug="${2:?--slug requires a value}"; shift ;;
      --excerpt)
        excerpt="${2:?--excerpt requires a value}"; shift ;;
      --visibility)
        visibility="${2:?--visibility requires a value}"; shift ;;
      --on-conflict)
        on_conflict="${2:?--on-conflict requires a value}"; shift ;;
      --skip-smoke)
        skip_smoke=1 ;;
      --skip-path-check)
        skip_path_check=1 ;;
      --smoke-url)
        smoke_url="${2:?--smoke-url requires a value}"; shift ;;
      --no-auto-dist)
        no_auto_dist=1 ;;
      -h|--help)
        usage; exit 0 ;;
      -*)
        echo "Error: unknown option '$1' for publish" >&2; exit 1 ;;
      *)
        if [ -z "$target" ]; then
          target="$1"
        else
          echo "Error: unexpected argument '$1'" >&2; exit 1
        fi
        ;;
    esac
    shift
  done

  if [ -z "$target" ] || [ ! -e "$target" ]; then
    echo "Error: target path does not exist: ${target:-<empty>}" >&2
    exit 1
  fi

  case "$visibility" in
    publish|private) ;;
    *) echo "Error: --visibility must be 'publish' or 'private'" >&2; exit 1 ;;
  esac

  case "$on_conflict" in
    error|rename|overwrite) ;;
    *) echo "Error: --on-conflict must be 'error', 'rename', or 'overwrite'" >&2; exit 1 ;;
  esac

  require_cmd curl
  require_cmd jq
  load_credentials

  local work_dir auth_cfg pkg_file resp_file http_code
  create_temp_dir work_dir
  auth_cfg="${work_dir}/curl-auth.cfg"
  write_curl_auth_config "$auth_cfg"
  pkg_file="$(prepare_upload_package "$target" "$work_dir" "$no_auto_dist" "$skip_path_check")"
  resp_file="${work_dir}/response.json"

  local curl_args=(
    -sS
    -X POST
    -K "$auth_cfg"
    -F "package=@${pkg_file}"
    -F "visibility=${visibility}"
    -F "on_conflict=${on_conflict}"
  )
  if [ -n "$title" ]; then curl_args+=(-F "title=${title}"); fi
  if [ -n "$slug" ]; then curl_args+=(-F "slug=${slug}"); fi
  if [ -n "$excerpt" ]; then curl_args+=(-F "excerpt=${excerpt}"); fi

  http_code="$(curl "${curl_args[@]}" -o "$resp_file" -w '%{http_code}' "${AISS_SITE_URL}/wp-json/ai-static-sites/v1/sites")"

  handle_site_mutation_response "publish" "$http_code" "$resp_file" "$visibility" "$skip_smoke" "$smoke_url"
}

cmd_update() {
  local post_id=""
  local target=""
  local title=""
  local slug=""
  local excerpt=""
  local visibility=""
  local skip_smoke=0
  local skip_path_check=0
  local smoke_url=""
  local no_auto_dist=0

  while [ "$#" -gt 0 ]; do
    case "$1" in
      --post-id)
        post_id="${2:?--post-id requires an ID}"; shift ;;
      --title)
        title="${2:?--title requires a value}"; shift ;;
      --slug)
        slug="${2:?--slug requires a value}"; shift ;;
      --excerpt)
        excerpt="${2:?--excerpt requires a value}"; shift ;;
      --visibility)
        visibility="${2:?--visibility requires a value}"; shift ;;
      --skip-smoke)
        skip_smoke=1 ;;
      --skip-path-check)
        skip_path_check=1 ;;
      --smoke-url)
        smoke_url="${2:?--smoke-url requires a value}"; shift ;;
      --no-auto-dist)
        no_auto_dist=1 ;;
      -h|--help)
        usage; exit 0 ;;
      -*)
        echo "Error: unknown option '$1' for update" >&2; exit 1 ;;
      *)
        if [ -z "$target" ]; then
          target="$1"
        else
          echo "Error: unexpected argument '$1'" >&2; exit 1
        fi
        ;;
    esac
    shift
  done

  require_numeric_post_id "$post_id" "update"

  if [ -n "$visibility" ]; then
    case "$visibility" in
      publish|private) ;;
      *) echo "Error: --visibility must be 'publish' or 'private'" >&2; exit 1 ;;
    esac
  fi

  require_cmd curl
  require_cmd jq
  load_credentials

  local work_dir auth_cfg resp_file http_code
  create_temp_dir work_dir
  auth_cfg="${work_dir}/curl-auth.cfg"
  write_curl_auth_config "$auth_cfg"
  resp_file="${work_dir}/response.json"

  local curl_args=(
    -sS
    -X POST
    -K "$auth_cfg"
  )

  if [ -n "$target" ]; then
    if [ ! -e "$target" ]; then
      echo "Error: target path does not exist: $target" >&2
      exit 1
    fi
    local pkg_file
    pkg_file="$(prepare_upload_package "$target" "$work_dir" "$no_auto_dist" "$skip_path_check")"
    curl_args+=(-F "package=@${pkg_file}")
  fi

  if [ -n "$title" ]; then curl_args+=(-F "title=${title}"); fi
  if [ -n "$slug" ]; then curl_args+=(-F "slug=${slug}"); fi
  if [ -n "$excerpt" ]; then curl_args+=(-F "excerpt=${excerpt}"); fi
  if [ -n "$visibility" ]; then curl_args+=(-F "visibility=${visibility}"); fi

  http_code="$(curl "${curl_args[@]}" -o "$resp_file" -w '%{http_code}' "${AISS_SITE_URL}/wp-json/ai-static-sites/v1/sites/${post_id}")"

  handle_site_mutation_response "update" "$http_code" "$resp_file" "$visibility" "$skip_smoke" "$smoke_url"
}

cmd_delete() {
  local post_id=""
  local force=0

  while [ "$#" -gt 0 ]; do
    case "$1" in
      --post-id)
        post_id="${2:?--post-id requires an ID}"; shift ;;
      --force)
        force=1 ;;
      -h|--help)
        usage; exit 0 ;;
      *)
        echo "Error: unknown argument '$1' for delete" >&2; exit 1 ;;
    esac
    shift
  done

  require_numeric_post_id "$post_id" "delete"

  require_cmd curl
  load_credentials

  local url="${AISS_SITE_URL}/wp-json/ai-static-sites/v1/sites/${post_id}"
  if [ "$force" -eq 1 ]; then
    url="${url}?force=true"
  fi

  local work_dir auth_cfg resp_file http_code
  create_temp_dir work_dir
  auth_cfg="${work_dir}/curl-auth.cfg"
  write_curl_auth_config "$auth_cfg"
  resp_file="${work_dir}/response.json"

  http_code="$(curl -sS -X DELETE -K "$auth_cfg" -o "$resp_file" -w '%{http_code}' "$url")"

  if [ "$http_code" -ge 200 ] && [ "$http_code" -lt 300 ]; then
    cat "$resp_file"
    return 0
  fi

  echo "Error: delete request failed with HTTP ${http_code}" >&2
  cat "$resp_file" >&2
  return 1
}

cmd_check_paths() {
  local target=""
  local json_mode=0
  local no_auto_dist=0

  while [ "$#" -gt 0 ]; do
    case "$1" in
      --json)
        json_mode=1
        ;;
      --no-auto-dist)
        no_auto_dist=1
        ;;
      -h|--help)
        usage
        exit 0
        ;;
      -*)
        echo "Error: unknown option '$1' for check-paths" >&2
        exit 1
        ;;
      *)
        if [ -z "$target" ]; then
          target="$1"
        else
          echo "Error: unexpected argument '$1'" >&2
          exit 1
        fi
        ;;
    esac
    shift
  done

  if [ -z "$target" ] || [ ! -e "$target" ]; then
    echo "Error: target path does not exist: ${target:-<empty>}" >&2
    exit 1
  fi

  if [ -d "$target" ]; then
    target="$(resolve_package_dir "$target" "$no_auto_dist")"
  fi

  local tmp_matches
  tmp_matches="$(mktemp)"
  # shellcheck disable=SC2064
  trap "rm -f '$tmp_matches'" RETURN

  scan_html_file() {
    local file="$1"
    awk -v fname="$file" '
      {
        rest = $0
        while (match(rest, /(^|[[:space:]])([Ss][Rr][Cc]|[Hh][Rr][Ee][Ff])[[:space:]]*=[[:space:]]*("\/[^"]*"|'\''\/[^'\'']*'\'')/)) {
          seg = substr(rest, RSTART, RLENGTH)
          rest = substr(rest, RSTART + RLENGTH)

          sub(/^[[:space:]]+/, "", seg)
          eq = index(seg, "=")
          attr = tolower(substr(seg, 1, eq - 1))
          gsub(/[[:space:]]+/, "", attr)

          val = substr(seg, eq + 1)
          gsub(/^[[:space:]]+/, "", val)
          # strip surrounding quotes
          val = substr(val, 2, length(val) - 2)

          if (val == "/" || substr(val, 1, 2) == "//" || substr(val, 1, 2) == "/#") {
            continue
          }
          printf "%s\t%d\t%s\t%s\n", fname, NR, attr, val
        }
      }
    ' "$file" >> "$tmp_matches"
  }

  if [ -f "$target" ]; then
    scan_html_file "$target"
  elif [ -d "$target" ]; then
    while IFS= read -r -d '' html_file; do
      scan_html_file "$html_file"
    done < <(
      find "$target" \
        \( -name .git -o -name node_modules -o -name __MACOSX -o -name .phpunit.cache \) -prune \
        -o -type f \( -iname '*.html' -o -iname '*.htm' \) -print0 | LC_ALL=C sort -z
    )
  fi

  local count
  count="$(wc -l < "$tmp_matches" | tr -d ' ')"

  if [ "$json_mode" -eq 1 ]; then
    require_cmd jq
    jq -Rn --argjson count "$count" '
      [inputs | select(length > 0) | split("\t") | {
        file: .[0],
        line: (.[1] | tonumber),
        attr: .[2],
        url: .[3]
      }] as $matches
      | {
        clean: ($count == 0),
        count: $count,
        matches: $matches
      }
    ' < "$tmp_matches"
  else
    if [ "$count" -gt 0 ]; then
      while IFS=$'\t' read -r m_file m_line m_attr m_url; do
        printf '%s:%s: %s="%s"\n' "$m_file" "$m_line" "$m_attr" "$m_url"
      done < "$tmp_matches"
    fi
  fi

  if [ "$count" -gt 0 ]; then
    return "$EXIT_PATH_ISSUE"
  fi
  return 0
}

resolve_package_dir() {
  local dir="$1"
  local no_auto_dist="${2:-0}"

  if [ "$no_auto_dist" -eq 0 ] && [ -f "$dir/package.json" ]; then
    local candidate
    for candidate in dist build out; do
      if [ -d "$dir/$candidate" ] && { [ -f "$dir/$candidate/index.html" ] || [ -f "$dir/$candidate/index.htm" ]; }; then
        echo "$dir/$candidate"
        return 0
      fi
    done
  fi

  echo "$dir"
}

cmd_package() {
  local target=""
  local out_file=""
  local no_auto_dist=0

  while [ "$#" -gt 0 ]; do
    case "$1" in
      --out)
        if [ "$#" -lt 2 ]; then
          echo "Error: --out requires a file path" >&2
          exit 1
        fi
        out_file="$2"
        shift
        ;;
      --no-auto-dist)
        no_auto_dist=1
        ;;
      -h|--help)
        usage
        exit 0
        ;;
      -*)
        echo "Error: unknown option '$1' for package" >&2
        exit 1
        ;;
      *)
        if [ -z "$target" ]; then
          target="$1"
        else
          echo "Error: unexpected argument '$1'" >&2
          exit 1
        fi
        ;;
    esac
    shift
  done

  if [ -z "$target" ] || [ ! -e "$target" ]; then
    echo "Error: target path does not exist: ${target:-<empty>}" >&2
    exit 1
  fi
  if [ -z "$out_file" ]; then
    echo "Error: --out <file> is required" >&2
    exit 1
  fi

  local out_dir
  out_dir="$(dirname "$out_file")"
  mkdir -p "$out_dir"

  if [ -f "$target" ]; then
    case "$(echo "$target" | tr '[:upper:]' '[:lower:]')" in
      *.html|*.htm)
        cp "$target" "$out_file"
        echo "$out_file"
        return 0
        ;;
      *)
        echo "Error: single-file package must be an .html or .htm file: $target" >&2
        exit 1
        ;;
    esac
  fi

  if [ ! -d "$target" ]; then
    echo "Error: unsupported target type: $target" >&2
    exit 1
  fi

  require_cmd zip

  local src_dir
  src_dir="$(resolve_package_dir "$target" "$no_auto_dist")"

  if [ ! -f "$src_dir/index.html" ] && [ ! -f "$src_dir/index.htm" ]; then
    echo "Error: directory does not contain index.html or index.htm: $src_dir" >&2
    exit 1
  fi

  local abs_out
  abs_out="$(cd "$out_dir" && pwd)/$(basename "$out_file")"
  rm -f "$abs_out"

  (
    cd "$src_dir"
    find . \
      \( -name '.git' -o -name 'node_modules' -o -name '.phpunit.cache' -o -name '__MACOSX' \) -prune \
      -o -type f \
      ! -name '.DS_Store' \
      ! -name 'Thumbs.db' \
      ! -name 'desktop.ini' \
      ! -name '.env' \
      ! -name '.env.*' \
      ! -name '*.pem' \
      ! -name '*.key' \
      -print | sed 's|^\./||' | LC_ALL=C sort | zip -q -@ "$abs_out"
  )

  echo "$out_file"
}

main() {
  if [ "$#" -lt 1 ]; then
    usage
    exit 1
  fi

  local subcmd="$1"
  shift

  case "$subcmd" in
    check-paths)
      cmd_check_paths "$@"
      ;;
    package)
      cmd_package "$@"
      ;;
    publish)
      cmd_publish "$@"
      ;;
    update)
      cmd_update "$@"
      ;;
    list)
      cmd_list "$@"
      ;;
    delete)
      cmd_delete "$@"
      ;;
    -h|--help|help)
      usage
      exit 0
      ;;
    *)
      echo "Error: unknown subcommand '$subcmd'" >&2
      usage
      exit 1
      ;;
  esac
}

main "$@"
