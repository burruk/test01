# Как выложить проект на GitHub

## Шаг 1. Создайте репозиторий на GitHub

1. Откройте https://github.com
2. Войдите в аккаунт
3. Нажмите **+** (справа вверху) → **New repository**
4. **Repository name:** `super-lasers` (или любое имя)
5. **Description:** `REST API для To-Do List на PHP + MySQL`
6. Выберите **Public**
7. **НЕ** ставьте галочки "Add a README" и ".gitignore" — репозиторий должен быть пустым
8. Нажмите **Create repository**

---

## Шаг 2. Откройте терминал в папке проекта

В **PowerShell** или **Git Bash** (если установлен Git):

```powershell
cd W:\html\super-lasers
```

---

## Шаг 3. Инициализация Git и первый коммит

Выполните команды по очереди (подставьте свой логин GitHub вместо `ВАШ_ЛОГИН`):

```bash
git init
git add .
git status
```

Проверьте, что в списке **нет** `api/config.json` (он в .gitignore и не попадёт в репозиторий).

```bash
git commit -m "Initial commit: Tasks API"
```

---

## Шаг 4. Подключение к GitHub и отправка

Замените `ВАШ_ЛОГИН` и `ИМЯ_РЕПОЗИТОРИЯ` на свои:

```bash
git remote add origin https://github.com/ВАШ_ЛОГИН/ИМЯ_РЕПОЗИТОРИЯ.git
git branch -M main
git push -u origin main
```

При первом `git push` GitHub попросит авторизацию:
- **Через браузер** — откроется окно, войдите в GitHub
- **Через токен** — если попросит пароль, создайте Personal Access Token: GitHub → Settings → Developer settings → Personal access tokens

---

## Шаг 5. Готово

Репозиторий опубликован. Адрес будет: `https://github.com/ВАШ_ЛОГИН/ИМЯ_РЕПОЗИТОРИЯ`

---

## Важно

- Файл `api/config.json` с паролями БД **не попадёт** в репозиторий (добавлен в .gitignore)
- Для других разработчиков: скопируйте `config.example.json` → `config.json` и заполните свои данные

---

## Полезные команды на будущее

| Команда | Что делает |
|---------|------------|
| `git status` | Посмотреть изменения |
| `git add .` | Добавить все изменения |
| `git commit -m "сообщение"` | Сохранить коммит |
| `git push` | Отправить на GitHub |
| `git pull` | Скачать изменения с GitHub |
