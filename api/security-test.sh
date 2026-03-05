#!/bin/bash
# Тесты безопасности API. Запуск: bash security-test.sh
# Установи BASE перед запуском: BASE=https://super-lasers.ru/api/tasks
BASE="${BASE:-https://super-lasers.ru/api/tasks}"

echo "=== Security API Test Report ==="
echo "Base URL: $BASE"
echo ""

# 1. SQL Injection
echo "1. SQL Injection (title)"
R=$(curl -s -w "\n%{http_code}" -X POST "$BASE" -H "Content-Type: application/json" -d '{"title":"'\''; DROP TABLE tasks; --","status":"new"}')
CODE=$(echo "$R" | tail -1)
BODY=$(echo "$R" | sed '$d')
ID=$(echo "$BODY" | grep -o '"id":[0-9]*' | cut -d: -f2)
if [ "$CODE" = "201" ] && [ -n "$ID" ]; then
  echo "   PASS: 201, id=$ID (payload stored as text, not executed)"
else
  echo "   FAIL: code=$CODE"
fi

# 2. XSS
echo "2. XSS (description)"
R=$(curl -s -w "\n%{http_code}" -X POST "$BASE" -H "Content-Type: application/json" -d '{"title":"XSS","description":"<script>alert(1)</script>","status":"new"}')
CODE=$(echo "$R" | tail -1)
BODY=$(echo "$R" | sed '$d')
ID=$(echo "$BODY" | grep -o '"id":[0-9]*' | cut -d: -f2)
if [ "$CODE" = "201" ] && [ -n "$ID" ]; then
  GET=$(curl -s "$BASE/$ID")
  if echo "$GET" | grep -q '<script>'; then
    echo "   FAIL: script tag still in stored data"
  else
    echo "   PASS: script tags stripped"
  fi
else
  echo "   FAIL: code=$CODE"
fi

# 3. Type mismatch
echo "3. Type mismatch (title=12345, user_id=not_an_int)"
R=$(curl -s -w "\n%{http_code}" -X POST "$BASE" -H "Content-Type: application/json" -d '{"title":12345,"user_id":"not_an_int","status":"new"}')
CODE=$(echo "$R" | tail -1)
if [ "$CODE" = "400" ]; then
  echo "   PASS: 400, user_id validation error"
else
  echo "   FAIL: code=$CODE (expected 400, not 500)"
fi

echo ""
echo "=== Done ==="
