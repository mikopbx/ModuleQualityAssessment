# REST API модуля: получение оценок

`GET /pbxcore/api/module-quality-assessment/v1/results/{changeTime}` возвращает оценки, сохранённые модулем `ModuleQualityAssessment`. Метод и ответ одинаковы на обеих АТС, отличается только авторизация.

Примеры рассчитаны на Bash, `curl` и `jq`; замените `pbx.example.com` на адрес своей АТС. Пароль запрашивается скрыто и не попадает в историю команд.

## MikoPBX 2026.10 и новее

Авторизация — заголовок `Authorization: Bearer <accessToken>`. Токен выдаёт API ядра v3, поэтому в адресе входа стоит `v3`, а в адресе метода модуля — `v1`.

```bash
(
  set -eo pipefail
  PBX=https://pbx.example.com
  JAR=$(mktemp); trap 'rm -f "$JAR"' EXIT
  read -rsp 'Пароль веб-интерфейса АТС: ' PASS; echo
  TOKEN=$(printf '%s' "$PASS" | jq -Rs '{login:"admin",password:.}' |
    curl -fsS -c "$JAR" -H 'Content-Type: application/json' --data-binary @- \
      "$PBX/pbxcore/api/v3/auth:login" | jq -er '.data.accessToken | strings | select(length > 0)')
  unset PASS
  curl -fsS -H "Authorization: Bearer $TOKEN" \
    "$PBX/pbxcore/api/module-quality-assessment/v1/results/1700000000"
)
```

- Токен действует около 15 минут (`expiresIn` = 900 секунд). Получив 401, повторите вход.
- При входе cookie `refreshToken` сохраняется в `$JAR`. Запрос `POST $PBX/pbxcore/api/v3/auth:refresh` с этим cookie выдаёт новый токен. Сам cookie запросы не авторизует, заголовок нужен всегда.
- Для постоянной интеграции в ядре есть API-ключи (страница `/admin-cabinet/api-keys`). Ключ передаётся тем же заголовком `Bearer`. Ключ с полными правами пропускается к любому методу; доступ ключа с ограниченными правами к этому методу модуля не проверялся.

## MikoPBX 2024.1

Здесь REST API авторизуется cookie сессии веб-интерфейса, Bearer-токенов ядро не принимает. Ключ `-k` в командах отключает проверку сертификата: он нужен для самоподписанного сертификата АТС, с доверенным сертификатом его лучше убрать.

```bash
(
  set -eo pipefail
  PBX=https://pbx.example.com
  JAR=$(mktemp); trap 'rm -f "$JAR"' EXIT
  read -rsp 'Пароль веб-интерфейса АТС: ' PASS; echo
  printf '%s' "$PASS" | curl -fsSk -c "$JAR" \
    -H 'X-Requested-With: XMLHttpRequest' \
    --data-urlencode 'login=admin' --data-urlencode 'password@-' \
    "$PBX/admin-cabinet/session/start" | jq -e '.success == true' >/dev/null
  unset PASS
  curl -fsSk -b "$JAR" "$PBX/pbxcore/api/module-quality-assessment/v1/results/1700000000"
)
```

- Вход всегда отвечает HTTP 200, результат — в поле `success`.
- Заголовок `X-Requested-With: XMLHttpRequest` обязателен: без него ответ не JSON.
- Сессия живёт 3600 секунд, затем вход нужно повторить.

## Параметр и ответ (обе версии)

`changeTime` — обязательный сегмент пути, Unix-время в секундах. Возвращаются записи со временем **строго больше** указанного, по возрастанию, не более 1000 за запрос. `0` — с самой первой записи.

Пример ответа (данные условные):

```json
{
    "result": true,
    "data": {
        "results": [
            {
                "id": 11,
                "quality": "4",
                "f_num": "1",
                "filename": "/storage/usbdisk1/mikopbx/media/custom/question-1",
                "linkedid": "mikopbx-1700000000.123",
                "callerid": "201",
                "changeTime": 1700000015
            }
        ]
    },
    "messages": [],
    "function": "",
    "processor": "",
    "pid": 1234
}
```

| Поле | Смысл |
|---|---|
| `id` | идентификатор записи, уникален в пределах АТС |
| `quality` | оценка, строка от `"1"` до `"5"` |
| `f_num` | номер вопроса в списке вопросов модуля |
| `filename` | путь на АТС к файлу, который звучал как вопрос (без расширения) |
| `linkedid` | идентификатор звонка, тот же, что в CDR |
| `callerid` | CallerID канала, на котором абонент ставил оценку |
| `changeTime` | время сохранения оценки, Unix-время в секундах |

На MikoPBX 2024.1 (PHP 7.4) `id` и `changeTime` тоже приходят строками, приводите их к числу на своей стороне.

На один звонок приходится несколько записей, по одной на каждый отвеченный вопрос. Способ ввода оценки (клавиша или голос) в ответе не различается. Если новых оценок нет, вернутся `result: true` и пустой `results`.

Для регулярной выкладки храните курсор `changeTime` после успешной обработки и отбрасывайте дубликаты по `id`. Надёжнее запрашивать с `changeTime` последней записи минус 1 секунда: записи одной секунды могут не поместиться в лимит 1000. Если за одну секунду накопилось 1000 записей или больше, полная выкладка не гарантирована: второго курсора у метода нет.

Ошибки:

- `401` — нет сессии или токена либо истёк их срок.
- `404` — неверный путь, пропущен сегмент времени или модуль не установлен.
- Ответ в виде `[]` вместо объекта — worker модуля не ответил на запрос.

## Дополнительно

- `GET /pbxcore/api/modules/ModuleQualityAssessment/check` проверяет связь с модулем, `GET /pbxcore/api/modules/ModuleQualityAssessment/reload` перезапускает его worker. Авторизация та же.
- С самой АТС авторизация не нужна: `curl http://127.0.0.1/pbxcore/api/module-quality-assessment/v1/results/0`.
