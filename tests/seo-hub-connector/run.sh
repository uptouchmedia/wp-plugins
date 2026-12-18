#!/usr/bin/env bash
# Integration test for seo-hub-connector against a real WordPress (Playground).
# Usage: tests/seo-hub-connector/run.sh <wordpress.org SEO plugin slug | none>
# Needs Node 24.18+ (required by the Playground CLI) and jq.
set -uo pipefail

SEO="${1:-none}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
HERE="$ROOT/tests/seo-hub-connector"
PORT="${PORT:-9400}"
BASE="http://127.0.0.1:$PORT"
CLI="@wp-playground/cli@3.1.66"
WORK="$(mktemp -d)"
FAILED=0

case "$SEO" in
  none) EXPECT_PLUGIN=none; SUPPORTED=true ;;
  wordpress-seo) EXPECT_PLUGIN=yoast; SUPPORTED=true ;;
  seo-by-rank-math) EXPECT_PLUGIN=rankmath; SUPPORTED=true ;;
  wp-seopress) EXPECT_PLUGIN=seopress; SUPPORTED=true ;;
  autodescription) EXPECT_PLUGIN=seoframework; SUPPORTED=true ;;
  all-in-one-seo-pack) EXPECT_PLUGIN=aioseo; SUPPORTED=true ;;
  slim-seo) EXPECT_PLUGIN=slimseo; SUPPORTED=false ;;
  *) echo "Unknown SEO plugin: $SEO" >&2; exit 2 ;;
esac

pass() { echo "  ok    $1"; }
fail() { echo "  FAIL  $1"; FAILED=1; }
check() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1 (expected '$3', got '$2')"; fi; }

node "$HERE/make-blueprint.mjs" "$SEO" > "$WORK/blueprint.json"
npx --yes "$CLI" server --port="$PORT" \
  --mount="$ROOT/plugins/seo-hub-connector:/wordpress/wp-content/plugins/seo-hub-connector" \
  --blueprint="$WORK/blueprint.json" > "$WORK/server.log" 2>&1 &
SERVER=$!
# npx starts the server as a child process: stop both.
trap 'pkill -P $SERVER 2>/dev/null; kill $SERVER 2>/dev/null; rm -rf "$WORK"' EXIT

# Ready once the blueprint's setup step has written its JSON (an early reply
# can be an empty 200 while Playground is still booting).
READY=0
for _ in $(seq 1 120); do
  if ! kill -0 "$SERVER" 2>/dev/null; then echo "The Playground server exited."; break; fi
  if curl -sf "$BASE/wp-content/uploads/seo-hub-test.json" -o "$WORK/setup.json" \
    && jq -e '.admin_pw and .page_url' "$WORK/setup.json" > /dev/null 2>&1; then
    READY=1; break
  fi
  sleep 3
done
if [ "$READY" != 1 ]; then
  echo "Playground did not start. Last reply for the setup file:"
  curl -s -o /dev/null -w "HTTP %{http_code}, %{size_download} bytes\n" "$BASE/wp-content/uploads/seo-hub-test.json" || true
  echo "Server log:"; grep -v EBADENGINE "$WORK/server.log" | tail -60; exit 1
fi

ADMIN="admin:$(jq -r .admin_pw "$WORK/setup.json")"
SUB="sub:$(jq -r .sub_pw "$WORK/setup.json")"
PAGE="$(jq -r .page_id "$WORK/setup.json")"
PAGE_URL="$(jq -r .page_url "$WORK/setup.json")"
API="$BASE/wp-json/seo-hub/v1"
TITLE="Custom Cakes in Wuse 2 SEOHUBTITLE"
DESC="Order custom celebration cakes baked fresh every morning SEOHUBDESC"
code() { curl -s -o "$WORK/body" -w "%{http_code}" "$@"; }
# Follows redirects, and fails the run outright if the page is empty, so the
# "not printed" checks below can never pass by reading nothing.
page_html() {
  local html
  local sep='?'
  case "$PAGE_URL" in *\?*) sep='&' ;; esac
  html="$(curl -sL "$PAGE_URL${sep}t=$RANDOM")"
  case "$html" in *"</html>"*) printf '%s' "$html" ;; *) echo "  FAIL  could not load $PAGE_URL" >&2; FAILED=1; printf 'PAGE-NOT-LOADED' ;; esac
}

echo "== $SEO"
echo "Status endpoint"
check "anonymous is refused" "$(code "$API/status")" 401
check "subscriber is refused" "$(code -u "$SUB" "$API/status")" 403
check "admin is allowed" "$(code -u "$ADMIN" "$API/status")" 200
check "reports the installed version" "$(jq -r .version "$WORK/body")" "$("$ROOT/bin/plugin-version.sh" seo-hub-connector)"
check "detects the SEO plugin" "$(jq -r .seo_plugin "$WORK/body")" "$EXPECT_PLUGIN"
check "reports support" "$(jq -r .supported "$WORK/body")" "$SUPPORTED"

echo "Writing"
check "missing post is 404" "$(code -u "$ADMIN" "$API/meta/999999")" 404
check "subscriber cannot write" \
  "$(code -u "$SUB" -X POST -H 'Content-Type: application/json' -d "{\"title\":\"x\"}" "$API/meta/$PAGE")" 403
STATUS="$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' \
  -d "{\"title\":\"$TITLE\",\"description\":\"$DESC\"}" "$API/meta/$PAGE")"
if [ "$SUPPORTED" = false ]; then
  check "unsupported SEO plugin refuses the write" "$STATUS" 409
  code -u "$ADMIN" "$API/meta/$PAGE" > /dev/null
  check "nothing was stored" "$(jq -r .title "$WORK/body")" ""
  page_html > "$WORK/page.html"
  grep -q "SEOHUBDESC" "$WORK/page.html" && fail "no description printed" || pass "no description printed"
else
  check "admin write accepted" "$STATUS" 200
  [ "$STATUS" = 200 ] || echo "    answer: $(head -c 500 "$WORK/body")"
  AIO_SETUP_ERR="$(jq -r '.aioseo_error // empty' "$WORK/setup.json")"
  [ -z "$AIO_SETUP_ERR" ] || echo "    All in One SEO's error when setting up the test page: $AIO_SETUP_ERR"
  VARS='Cakes %%sep%% %category% 100%ABV %e9'
  code -u "$ADMIN" -X POST -H 'Content-Type: application/json' \
    -d "$(jq -n --arg t "$VARS" '{title: $t}')" "$API/meta/$PAGE" > /dev/null
  # SEO plugins run their own cleaning on their fields (Yoast removes "%xx"
  # unless it is part of a %%variable%%), so exact checks apply to the
  # connector's own fields only. For the others, show what was stored.
  if [ "$SEO" = none ]; then
    check "keeps SEO plugin variables and % signs" "$(jq -r .title "$WORK/body")" "$VARS"
  else
    echo "  info  $SEO stored '$VARS' as '$(jq -r .title "$WORK/body")'"
  fi
  code -u "$ADMIN" -X POST -H 'Content-Type: application/json' \
    -d "$(jq -n --arg t "  <b>Two</b>
lines I <3 cakes & tea  " '{title: $t}')" "$API/meta/$PAGE" > /dev/null
  if [ "$SEO" = none ]; then
    check "strips tags and line breaks, keeps a lone <" "$(jq -r .title "$WORK/body")" "Two lines I <3 cakes & tea"
  else
    echo "  info  $SEO stored a tagged two-line title as '$(jq -r .title "$WORK/body")'"
  fi
  code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d "{\"title\":\"$TITLE\"}" "$API/meta/$PAGE" > /dev/null
  check "write returns the stored title" "$(jq -r .title "$WORK/body")" "$TITLE"
  check "read back" "$(code -u "$ADMIN" "$API/meta/$PAGE")" 200
  check "read returns the description" "$(jq -r .description "$WORK/body")" "$DESC"

  echo "Rendered page"
  page_html > "$WORK/page.html"
  HTML="$(cat "$WORK/page.html")"
  TITLE_TAG="$(printf '%s' "$HTML" | tr '\n' ' ' | grep -o '<title>[^<]*</title>' | head -1)"
  case "$TITLE_TAG" in *SEOHUBTITLE*) pass "custom title is shown ($TITLE_TAG)" ;; *) fail "custom title is shown (got '$TITLE_TAG')" ;; esac
  COUNT="$(printf '%s' "$HTML" | grep -o 'name="description"[^>]*' | grep -c SEOHUBDESC)"
  check "description printed exactly once" "$COUNT" 1
  ALL_DESC="$(printf '%s' "$HTML" | grep -o '<meta[^>]*name="description"[^>]*>' | wc -l | tr -d ' ')"
  check "only one description tag on the page" "$ALL_DESC" 1

  echo "Clearing"
  check "clear description" "$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d '{"description":""}' "$API/meta/$PAGE")" 200
  check "description is empty" "$(jq -r .description "$WORK/body")" ""
  check "title is untouched" "$(jq -r .title "$WORK/body")" "$TITLE"
  page_html > "$WORK/page.html"
  grep -q "SEOHUBDESC" "$WORK/page.html" && fail "cleared description is gone from the page" || pass "cleared description is gone from the page"

  if [ "$SEO" = all-in-one-seo-pack ]; then
    echo "All in One SEO's own record"
    check "row read" "$(code -u "$ADMIN" "$BASE/wp-json/seo-hub-test/v1/aioseo/$PAGE")" 200
    check "title saved in its table" "$(jq -r .title "$WORK/body")" "$TITLE"
    check "cleared description is empty (null) in its table" "$(jq -r .description "$WORK/body")" null
    check "post meta mirror has the title" "$(jq -r .meta_title "$WORK/body")" "$TITLE"
    check "post meta mirror has no description" "$(jq -r .meta_description "$WORK/body")" ""
    check "noindex setting untouched" "$(jq -r .robots_noindex "$WORK/body")" true
    check "social title untouched" "$(jq -r .og_title "$WORK/body")" KEEP-OG-TITLE
  fi
fi

echo "Image alt text inside content"
ATT="$(jq -r .att_id "$WORK/setup.json")"
IMGPOST="$(jq -r .img_post "$WORK/setup.json")"
content() { curl -s -u "$ADMIN" "$BASE/wp-json/wp/v2/posts/$IMGPOST?context=edit&_fields=content" | jq -r .content.raw; }
# The alt text of each image in order, "(none)" when it has no alt attribute.
alts() { content | grep -o '<img[^>]*>' | sed -E -e 's/.*alt="([^"]*)".*/\1/' -e t -e 's/.*/(none)/' | tr '\n' '|'; }
post_alt() { code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d "$1" "$API/image-alt/${2:-$IMGPOST}"; }
check "reports the image_alt feature" "$(code -u "$ADMIN" "$API/status" > /dev/null; jq -r '.features | index("image_alt") != null' "$WORK/body")" true
check "subscriber cannot write" "$(code -u "$SUB" -X POST -H 'Content-Type: application/json' -d "{\"alt\":\"x\",\"attachment_id\":$ATT}" "$API/image-alt/$IMGPOST")" 403
check "missing post is 404" "$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d "{\"alt\":\"x\",\"attachment_id\":$ATT}" "$API/image-alt/999999")" 404
check "needs an image to match" "$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d '{"alt":"x"}' "$API/image-alt/$IMGPOST")" 400
check "fill in by attachment" "$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d "{\"alt\":\"Chocolate cake <b>on</b> a stand\",\"attachment_id\":$ATT}" "$API/image-alt/$IMGPOST")" 200
check "matched every use of the attachment" "$(jq -r .matched "$WORK/body")" 3
check "changed only the one without alt text" "$(jq -r .updated "$WORK/body")" 1
check "left the cover block alone" "$(jq -r .skipped_cover "$WORK/body")" 1
check "fill in by host and path at another size" "$(post_alt '{"alt":"Sale banner","image_key":"cdn.example.test/img/sale-banner.png"}')" 200
check "matched the banner" "$(jq -r .updated "$WORK/body")" 1
check "alt text in the content" "$(alts)" "Chocolate cake on a stand|Sale banner|Keep this||||"
check "same alt again changes nothing" "$(post_alt "{\"alt\":\"Chocolate cake on a stand\",\"attachment_id\":$ATT}" > /dev/null; jq -r .updated "$WORK/body")" 0
check "refuses to overwrite with nothing" "$(post_alt "{\"alt\":\"\",\"attachment_id\":$ATT,\"overwrite\":true}")" 400
check "overwrite when asked" "$(post_alt "$(jq -n --argjson a "$ATT" '{alt: "Cake & \"tea\"", attachment_id: $a, overwrite: true}')")" 200
check "overwrote both content images, not the cover" "$(jq -r .updated "$WORK/body")" 2
case "$(content)" in *'alt="Cake &amp; &quot;tea&quot;"'*) pass "quotes and ampersands are escaped" ;; *) fail "quotes and ampersands are escaped" ;; esac
check "content still has its four image blocks" "$(content | grep -o '<!-- wp:image' | wc -l | tr -d ' ')" 4
check "the other month's cake-photo.jpg was not touched" "$(alts | cut -d'|' -f6)" ""
REVS="$(curl -s -u "$ADMIN" "$BASE/wp-json/wp/v2/posts/$IMGPOST/revisions?_fields=id" | jq length)"
[ "${REVS:-0}" -ge 1 ] && pass "a revision was saved ($REVS)" || fail "a revision was saved (got '$REVS')"

echo "Media usage"
M() { jq -r ".media.$1" "$WORK/setup.json"; }
IDS="[$ATT,$(M unused),$(M numbered),$(M acf),$(M featured),$(M in_draft),$(M builder),$(M icon),$(M gallery),$(M edited),$(M serial),$(M excerpt),$(M no_file),$PAGE,999999]"
usage() { jq -r ".results[\"$1\"].$2" "$WORK/body"; }
check "reports the media_usage feature" "$(code -u "$ADMIN" "$API/status" > /dev/null; jq -r '.features | index("media_usage") != null' "$WORK/body")" true
check "subscriber cannot check usage" "$(code -u "$SUB" -X POST -H 'Content-Type: application/json' -d "{\"ids\":$IDS}" "$API/media-usage")" 403
check "check usage" "$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d "{\"ids\":$IDS}" "$API/media-usage")" 200
check "image in post content is used" "$(usage "$ATT" used)" true
check "image used nowhere is unused" "$(usage "$(M unused)" used)" false
[ "$(usage "$(M unused)" used)" = false ] || echo "    found in: $(jq -c ".results[\"$(M unused)\"].where" "$WORK/body")"
check "a bare number in an unrelated setting is not a use" "$(usage "$(M numbered)" used)" false
check "image ID in an ACF image field is used" "$(usage "$(M acf)" used)" true
check "featured image is used" "$(usage "$(M featured)" used)" true
check "featured image says where" "$(usage "$(M featured)" 'where[0].label' | grep -c 'featured image')" 1
check "image only in a draft is used" "$(usage "$(M in_draft)" used)" true
check "image only in page-builder data is used" "$(usage "$(M builder)" used)" true
check "site icon is used" "$(usage "$(M icon)" used)" true
check "image only in a gallery shortcode is used" "$(usage "$(M gallery)" used)" true
check "edited image used under its old file name is used" "$(usage "$(M edited)" used)" true
check "image ID inside a serialized setting is used" "$(usage "$(M serial)" used)" true
check "image only in an excerpt is used" "$(usage "$(M excerpt)" used)" true
check "image with no file is never reported unused" "$(usage "$(M no_file)" used)" true
check "a page is not an attachment" "$(usage "$PAGE" exists)" false
check "a missing ID does not exist" "$(usage 999999 exists)" false
check "at most 20 IDs" "$(code -u "$ADMIN" -X POST -H 'Content-Type: application/json' -d "{\"ids\":$(seq 1 21 | jq -s -c .)}" "$API/media-usage")" 400

echo "Internal links"
LINKPOST="$(jq -r .link_post "$WORK/setup.json")"
ELPOST="$(jq -r .el_post "$WORK/setup.json")"
post_link() { code -u "${3:-$ADMIN}" -X POST -H 'Content-Type: application/json' -d "$1" "$API/internal-link/${2:-$LINKPOST}"; }
link_body() { jq -n --arg u "$PAGE_URL" --arg p "$1" --argjson r "${2:-false}" '{phrase: $p, url: $u, remove: $r}'; }
raw() { curl -s -u "$ADMIN" "$BASE/wp-json/wp/v2/posts/$LINKPOST?context=edit&_fields=content" | jq -r .content.raw; }
HREF="<a href=\"$PAGE_URL\">"
check "reports the internal_links feature" "$(code -u "$ADMIN" "$API/status" > /dev/null; jq -r '.features | index("internal_links") != null' "$WORK/body")" true
check "subscriber cannot add links" "$(post_link "$(link_body 'celebration cakes')" "$LINKPOST" "$SUB")" 403
check "refuses odd link text" "$(post_link "$(link_body 'cakes <b>')")" 400
check "refuses another site" "$(post_link '{"phrase":"celebration cakes","url":"https://example.com/"}')" 400
check "refuses a link to the page itself" "$(post_link "$(jq -n --arg u "$PAGE_URL" '{phrase: "fresh", url: $u}')" "$PAGE")" 400
check "words not on the page" "$(post_link "$(link_body 'wedding dresses')")" 404
check "words found, but not in that sentence" "$(post_link "$(jq -n --arg u "$PAGE_URL" '{phrase: "celebration cakes", url: $u, before: "Nothing like this"}')")" 404
check "says why" "$(jq -r .code "$WORK/body")" seo_hub_context_not_found
check "adds the link" "$(post_link "$(jq -n --arg u "$PAGE_URL" '{phrase: "Celebration Cakes", url: $u, before: "We bake fresh", after: "to order."}')")" 200
check "in the content" "$(jq -r .where "$WORK/body")" content
check "on the words as written" "$(jq -r .text "$WORK/body")" "celebration cakes"
check "in the paragraph, not the heading" "$(raw | grep -c "<h2>Celebration cakes</h2>.*<strong>fresh</strong> ${HREF}celebration cakes</a> to order")" 1
check "still two blocks" "$(raw | grep -o '<!-- wp:' | wc -l | tr -d ' ')" 2
check "a page that already links is refused" "$(post_link "$(link_body 'to order')")" 409
check "takes the link back" "$(post_link "$(link_body 'celebration cakes' true)")" 200
check "the words stay, the link goes" "$(raw | grep -c "<strong>fresh</strong> celebration cakes to order")" 1
check "nothing left to take back" "$(post_link "$(link_body 'celebration cakes' true)")" 404
REVS="$(curl -s -u "$ADMIN" "$BASE/wp-json/wp/v2/posts/$LINKPOST/revisions?_fields=id" | jq length)"
[ "${REVS:-0}" -ge 2 ] && pass "revisions were saved ($REVS)" || fail "revisions were saved (got '$REVS')"
eldata() { curl -s -u "$ADMIN" "$BASE/wp-json/seo-hub-test/v1/elementor/$ELPOST" | jq -r "$1"; }
check "adds the link on an Elementor page" "$(post_link "$(link_body 'celebration cakes')" "$ELPOST")" 200
check "in Elementor's data" "$(jq -r .where "$WORK/body")" elementor
check "in the text widget" "$(eldata '.data[0].elements[1].settings.editor')" "<p>Ask about our ${HREF}celebration cakes</a>.</p>"
check "not the heading widget" "$(eldata '.data[0].elements[0].settings.title')" "Celebration cakes"
check "an Elementor page that already links is refused" "$(post_link "$(link_body 'celebration cakes')" "$ELPOST")" 409
check "takes it back on Elementor" "$(post_link "$(link_body 'celebration cakes' true)" "$ELPOST")" 200
check "the Elementor text is as before" "$(eldata '.data[0].elements[1].settings.editor')" "<p>Ask about our celebration cakes.</p>"

echo "Updates"
check "update check runs" "$(code -u "$ADMIN" "$BASE/wp-json/seo-hub-test/v1/update-check")" 200
check "offers the newest usable release, found on page 2" "$(jq -r .offered "$WORK/body")" 90.4.0
check "with its zip" "$(jq -r .package "$WORK/body")" \
  "https://github.com/uptouchmedia/wp-plugins/releases/download/seo-hub-connector/v90.4.0/seo-hub-connector.zip"
check "with the PHP minimum from its manifest" "$(jq -r .requires_php "$WORK/body")" 7.4
check "leaves other plugins alone" "$(jq -r .foreign_result "$WORK/body")" false
check "reads two pages of releases" "$(jq -r .api_calls "$WORK/body")" 2
check "reads the manifest once" "$(jq -r .manifest_calls "$WORK/body")" 1

if [ "$FAILED" != 0 ]; then
  echo "Some checks failed. Server log:"; tail -40 "$WORK/server.log"; exit 1
fi
echo "All checks passed."
