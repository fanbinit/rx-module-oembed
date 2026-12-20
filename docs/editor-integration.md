# 다른 에디터 통합 매뉴얼

oEmbed 모듈은 CKEditor 4 만을 대상으로 paste 훅 JS 를 기본 제공합니다(`tpl/js/_ckeditor.js`).
다른 에디터(Draft.js, Quill, TinyMCE, ProseMirror 등) 에서는 이 문서를 참고해
직접 통합하면 됩니다. 핵심은 단 두 가지입니다.

1. 사용자가 URL 을 붙여넣으면 `procOembedFetch` 액션을 호출해 변환 결과를 받습니다.
2. 응답에 담긴 `wrapped_html` 을 에디터가 안전한 방법으로 본문에 삽입합니다.

`wrapped_html` 은 paste 시점의 임베드/카드 마크업을 포함하고 있고 본문에 그대로
저장 · 출력됩니다. 서버 측 후처리(예: transHTML 같은 EditorHandler)는 사용하지
않으므로 통합 측에서 출력 변환을 따로 구현할 필요도 없고, 반대로 에디터 sanitizer
가 내부의 `<iframe>` / 카드 노드를 떨어뜨리지 않도록 주의해야 합니다.

## 1. API 시그니처

### 요청

```
POST /index.php?module=oembed&act=procOembedFetch
Content-Type: application/x-www-form-urlencoded
X-Requested-With: XMLHttpRequest
X-CSRF-Token: <Rhymix CSRF 토큰>

url=<붙여넣은 URL>
&_rx_csrf_token=<토큰>
&width=640    (선택)
&height=360   (선택)
```

`url` 은 **단독으로 들어온 URL** 만 보내세요. 본문 안에 섞인 URL 을 자동으로 잘라
보내면 사용자가 의도한 컨텍스트를 잃을 수 있습니다.

### 응답

```json
// 1) provider 매칭 성공 → iframe/blockquote 임베드
{
  "kind": "embed",
  "wrapped_html": "<div data-oembed-type=\"multimedia\" data-oembed-provider=\"Youtube\" data-url=\"...\" contenteditable=\"false\"><iframe ...></iframe></div>",
  "url": "https://www.youtube.com/watch?v=...",
  "provider": "Youtube"
}

// 2) provider 매칭 실패 + OG 메타 발견 → 미리보기 카드
{
  "kind": "card",
  "wrapped_html": "<div data-oembed-type=\"card\" data-url=\"...\" contenteditable=\"false\"><figure contenteditable=\"false\">...</figure></div>",
  "url": "https://example.com/article"
}

// 3) 둘 다 실패
{ "kind": "fail" }
```

응답으로 받은 `wrapped_html` 의 `<div>` wrapper 에는 `data-oembed-type`
(wrapper 식별자 겸 종류 — `social` / `multimedia` / `card`), `data-url` (참조용),
`contenteditable="false"` 가 붙어 있고, provider 매칭 임베드에는
`data-oembed-provider`, 섬네일·OG 이미지가 첨부로 등록된 경우에는
`data-oembed-file-srl` 이 추가됩니다. 임베드 차원이나 카드 메타 같은 정보는 안쪽
HTML 에 이미 포함되어 있으므로 wrapper 단계에서 중복으로 가져갈 필요가 없습니다.
종류(embed/card) 와 provider 이름은 응답 JSON 의 `kind`, `provider` 필드에서도
받을 수 있습니다.

> **`editor_component` 속성은 붙이지 마세요.** v1.0.4 까지는 wrapper 에
> `editor_component="oembed"` 가 있었지만, `oembed` 는 Rhymix 에 등록된 에디터
> 컴포넌트가 아니어서 최신 코어 (RVE-2026-31 패치 이후) 는 이 속성을 저장 시
> 제거하고, 본문에 남아 있으면 출력 시 태그를 통째로 비웁니다. 통합 코드가
> wrapper 를 찾을 때는 `[data-oembed-type]` 셀렉터를 사용하세요.

## 2. 통합 시 권장 흐름

```
사용자 paste 이벤트
    ↓
URL 단독 여부 확인 (정규식)
    ↓
sessionStorage 에 실패 호스트 캐시 hit 면 종료
    ↓
placeholder 노드 삽입 (예: <p data-oembed-pending="1"><a href="URL">URL</a></p>)
    ↓
fetch('/index.php?module=oembed&act=procOembedFetch', { ... })
    ↓
응답 kind 가 'embed' 또는 'card' 이고 wrapped_html 이 있으면 placeholder 교체
실패면 호스트를 sessionStorage 에 기록하고 placeholder 의 data-* 속성만 제거
```

placeholder 패턴을 쓰는 이유는 fetch 가 비동기이기 때문입니다. paste 시점에
즉시 텍스트 링크라도 보여줘야 사용자가 빈 화면을 보지 않습니다.

모바일에서 주소가 들어오는 길은 `text/plain` 붙여넣기만이 아닙니다. 기본 구현
(`tpl/js/_ckeditor.js`) 은 아래 두 경우도 붙여넣기로 처리합니다.

- **iOS 공유 메뉴의 "복사"**: 클립보드에 `text/uri-list` 만 있고 `text/plain` 은
  비어 있습니다. `text/plain` 이 비면 `text/uri-list` 에서 (주석 `#` 줄을 뺀) 주소
  하나를 읽으세요.
- **Android Gboard 의 클립보드 추천 칩·클립보드 패널**: `paste` 이벤트 없이 주소
  전체가 `beforeinput` (`inputType: 'insertText'`) 한 번으로 들어옵니다. 키 입력은
  한 글자씩, 고른 추천 낱말은 낱말 하나씩 오므로, 조합 중이 아니고 취소할 수 있는
  `insertText` 의 `data` 가 주소 하나뿐이면 기본 입력을 막고 붙여넣기 흐름으로
  넘기면 됩니다.

## 3. 마크업을 본문에 삽입할 때

`wrapped_html` 은 **신뢰 가능한 서버 출력** 이지만, 그래도 에디터가 제공하는
안전한 삽입 API 를 사용하는 것을 권장합니다.

| 에디터 | 안전한 삽입 방식 |
| --- | --- |
| **CKEditor 4** | `CKEDITOR.dom.element.createFromHtml(html, editor.document)` 후 `replace(node)` |
| **CKEditor 5** | `editor.model.change(...)` 안에서 `viewToModelClipboard` + `editor.model.insertContent(...)` |
| **TinyMCE** | `editor.insertContent(html)` |
| **Quill** | `quill.clipboard.dangerouslyPasteHTML(index, html)` (이름과 달리 quill 자체 sanitizer 통과) |
| **Draft.js** | `convertFromHTML` → `Modifier.replaceWithFragment` |
| **ProseMirror** | `DOMParser.fromSchema(schema).parseSlice(...)` 후 `tr.replaceSelectionWith(...)` |

`innerHTML = ...` 로 직접 주입하는 것은 가급적 피하세요. 에디터별 sanitizer 와
스키마를 우회하면 클래스/속성이 의도와 다르게 떨어져 나갈 수 있습니다.

## 4. 본문 저장과 출력

저장 시 본문에는 `wrapped_html` 이 통째로(`<div data-oembed-type="..." data-...>`
와 그 안의 `<iframe>` / 카드 마크업까지) 남고, 출력 시에도 같은 마크업이 그대로
나갑니다. 따라서 통합 코드 측에서는:

- 저장 전 본문에서 oembed 마크업을 *지우거나 변형하지 마세요* — 특히 sanitizer 가
  자식 노드(`<iframe>` 등)를 떨어뜨리면 출력에서 빈 div 만 남습니다.
- 출력 변환 로직을 따로 구현할 필요가 없습니다 — 별도 후처리가 없습니다.

v1.0.4 이하에서 저장되어 `editor_component="oembed"` 가 남아 있는 본문은
모듈이 글 보기 / 댓글 목록 렌더 직전에 현재 형태로 정규화해서 내보냅니다
(DB 는 수정하지 않으며, 해당 글을 다시 저장하면 속성이 영구히 사라집니다).
이 정규화는 이전 버전에서 업데이트한 사이트에서만 켜지며, 어드민 → oEmbed →
기본 설정의 "이전 버전 게시물 호환" 으로 조정할 수 있습니다.
HTML 페이지가 아닌 경로 (JSON API 등) 로 본문을 직접 읽어 가는 통합 코드는 구
속성이 그대로 들어 있을 수 있으므로, wrapper 판별을 `editor_component` 가 아닌
`data-oembed-type` 으로 해야 신·구 본문을 모두 처리할 수 있습니다.

대신 한 가지 한계가 있습니다: Provider 의 `buildEmbed` 결과나 카드 템플릿이
나중에 바뀌어도 **이미 작성된 글에는 소급 반영되지 않습니다**. 본문을 다시
저장해야 새 마크업으로 교체됩니다. 단, **외부 SDK `<script>` 만은 예외** —
Instagram embed.js / Facebook sdk.js / X widgets.js 같은 활성화 스크립트는
본문에 함께 저장되지 않고, 글 보기 페이지에서 `_render.js` 가
`DOMContentLoaded` 시점에 본문 DOM 을 검사해 provider 가 선언한 selector 와
매칭되는 노드가 있을 때만 `<head>` 에 동적으로 추가합니다. 본문에는 selector
가 가리키는 CSS 클래스(예: `class="instagram-media"`) 만 살아 있으면 되고,
SDK URL 은 모듈을 업데이트할 때 자동으로 교체됩니다. 이 구조 덕분에 통합 측
sanitizer 가 본문 안의 `<script>` 태그를 차단해도 임베드는 정상 작동합니다
— 본문엔 처음부터 `<script>` 가 박제되지 않으므로 HTMLPurifier 같은 저장
단계 sanitizer 와 호환됩니다.

## 5. CSRF 토큰

Rhymix 는 모든 POST 액션에 CSRF 토큰을 요구합니다. 토큰은 다음 위치 중 하나에서
얻을 수 있습니다.

```js
// 옵션 A: 전역 변수 (Rhymix 가 layout 에 자동 출력)
const token = window.rx_csrf_token;

// 옵션 B: 메타 태그
const token = document.querySelector('meta[name="csrf-token"]')?.content;
```

요청 시 `X-CSRF-Token` 헤더와 `_rx_csrf_token` 폼 필드 둘 다 보내면 가장 안전합니다.

## 6. 실패 호스트 캐시

OG 메타가 전혀 없는 페이지는 두 번째 시도도 똑같이 실패합니다. 사용자 경험을
위해 첫 실패 시 호스트를 `sessionStorage` 에 기록하고, 같은 호스트에 대해서는
즉시 일반 링크로만 두는 것을 권장합니다.

```js
const FAILED_KEY = 'oembed:failed_hosts';
const failed = JSON.parse(sessionStorage.getItem(FAILED_KEY) || '{}');
const host = new URL(url).host;
if (failed[host]) return;  // 즉시 종료
// 모듈이 { kind: 'fail' } 로 답했고 provider 가 없을 때만
if (resp.kind === 'fail' && !resp.provider) {
  failed[host] = Date.now();
  sessionStorage.setItem(FAILED_KEY, JSON.stringify(failed));
}
```

기록하는 것은 모듈이 직접 내린 실패 답뿐입니다. 요청 자체의 실패 (네트워크 끊김,
HTTP 오류, JSON 이 아닌 응답) 는 그 주소와 무관하므로 기록하지 마세요. 기록하면
모바일에서 망이 바뀌는 순간 한 번 실패한 것만으로 YouTube 같은 호스트가 통째로
막힙니다. `provider` 가 함께 오면 알려진 provider 의 일시적 실패라는 뜻이므로 역시
기록하지 않습니다.

`sessionStorage` 는 탭 단위라서 같은 탭에서는 새로고침해도 남습니다. 기본 구현
(`tpl/js/_ckeditor.js`) 처럼 기록마다 시각을 두고 1시간이 지나면 지우는 것을
권장합니다. 운영자가 어드민에서 캐시를 강제로 비우게 할 필요는 없습니다.

## 7. 참고: 기본 CKEditor 4 통합 코드

전체 구현은 `tpl/js/_ckeditor.js` 를 참고하세요. 약 170줄짜리 단일 파일이며,
다른 에디터로 옮길 때 가장 좋은 출발점이 됩니다.
