# REST API модуля: получение оценок

`GET /pbxcore/api/module-quality-assessment/v1/results/{changeTime}` возвращает оценки, сохранённые модулем `ModuleQualityAssessment`. Метод и ответ одинаковы на обеих АТС, отличается только авторизация.

Во всех примерах замените `pbx.example.com` на адрес своей АТС, а `ПАРОЛЬ` — на пароль веб-интерфейса.

## MikoPBX 2026.10 и новее

Авторизация — заголовок `Authorization: Bearer <accessToken>`. Токен выдаёт API ядра v3, поэтому в адресе входа стоит `v3`, а в адресе метода модуля — `v1`.

1. Получите токен:

```bash
curl -X POST 'https://pbx.example.com/pbxcore/api/v3/auth:login' \
  -H 'Content-Type: application/json' \
  --data '{"login":"admin","password":"ПАРОЛЬ"}'
```

Ответ (сокращённо):

```json
{
    "result": true,
    "data": {
        "accessToken": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
        "tokenType": "Bearer",
        "expiresIn": 900,
        "login": "admin"
    }
}
```

2. Возьмите значение `data.accessToken` и подставьте его в заголовок следующего запроса:

```bash
curl 'https://pbx.example.com/pbxcore/api/module-quality-assessment/v1/results/1700000000' \
  -H 'Authorization: Bearer eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...'
```

Токен действует 15 минут (`expiresIn` — в секундах). Получив 401, запросите новый токен. Для постоянной интеграции в ядре есть API-ключи (страница `/admin-cabinet/api-keys`): ключ передаётся тем же заголовком `Bearer`.

## MikoPBX 2024.1

Bearer-токенов ядро не принимает, авторизация — cookie сессии веб-интерфейса.

1. Войдите и сохраните cookie в файл `cookies.txt`:

```bash
curl -k -c cookies.txt 'https://pbx.example.com/admin-cabinet/session/start' \
  -H 'X-Requested-With: XMLHttpRequest' \
  --data 'login=admin&password=ПАРОЛЬ'
```

В ответе должно быть `"success":true`. Заголовок `X-Requested-With` обязателен.

2. Выполните запрос с сохранённым cookie:

```bash
curl -k -b cookies.txt 'https://pbx.example.com/pbxcore/api/module-quality-assessment/v1/results/1700000000'
```

Сессия живёт час. Ключ `-k` нужен для самоподписанного сертификата АТС. Если в пароле есть символы `&`, `+` или `%`, передайте его через `--data-urlencode 'password=ПАРОЛЬ'`.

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
