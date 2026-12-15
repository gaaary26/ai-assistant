# 高雄 YouBike AI 查詢助理

用自然語言查詢高雄 YouBike 的即時車況與歷史趨勢。AI agent 會自己決定要呼叫哪些工具（搜尋站點、找附近站點、查歷史趨勢、行政區統計），並在畫面上顯示每次呼叫的參數與結果，回答都根據實際資料，不靠模型猜測。

> 「美麗島站附近現在哪裡還有車？」
> 「新興區過去 6 小時哪一站最常沒車？」
> 「左營各站現在的空位狀況？」

![高雄 YouBike AI 查詢助理操作畫面](docs/demo.png)

## 功能

- **Tool-calling AI agent**：5 個工具，agent 最多可連續推理 8 步，讓模型能先找站點、再取座標、再查附近站點。
- **即時資料同步**：每 10 分鐘從高雄市政府開放資料 API 同步全市站點狀態。
- **歷史趨勢**：保留 7 天的站點快照，可依小時彙總查詢可借車輛與空位。
- **多家 AI 供應商**：支援 OpenAI、Anthropic、Gemini、Groq、xAI、DeepSeek、Mistral、OpenRouter，使用者自備 API key。
- **工具呼叫透明化**：前端顯示 agent 呼叫了哪些工具、帶了什麼參數、得到什麼結果。

## 架構

```mermaid
flowchart LR
    subgraph Ingestion["資料收集（每 10 分鐘）"]
        API["高雄市政府<br/>YouBike 開放資料 API"] --> Job["SyncKaohsiungBikeStations<br/>Queue Job"]
        Job -->|upsert| Stations[("bike_stations<br/>最新狀態")]
        Job -->|insert| Snapshots[("bike_station_snapshots<br/>時序快照，保留 7 天")]
    end

    subgraph Query["查詢"]
        UI["Vue 3 + Inertia<br/>聊天介面"] -->|"訊息 + 對話紀錄<br/>+ 使用者 API key"| Ctrl["ToolAssistantController"]
        Ctrl --> Agent["ToolAssistant Agent<br/>Laravel AI SDK"]
        Agent <-->|prompt / tool calls| LLM["LLM 供應商"]
        Agent --> Tools["Tools<br/>SearchBikeStations<br/>FindNearbyBikeStations<br/>GetBikeStationHistory<br/>GetDistrictBikeSummary<br/>GetCurrentTime"]
        Tools --> Stations
        Tools --> Snapshots
    end
```

### AI 工具

| 工具                     | 用途                                                                 |
| ------------------------ | -------------------------------------------------------------------- |
| `SearchBikeStations`     | 依站名、地址關鍵字或行政區搜尋站點，回傳最新可借／可還數量           |
| `FindNearbyBikeStations` | 依座標找出半徑內最近的站點，可篩選「有車可借」或「有位可還」         |
| `GetBikeStationHistory`  | 查單一站點過去數小時的每小時平均、最小、最大可借車數                 |
| `GetDistrictBikeSummary` | 各行政區的站點數、可借車數、電輔車數、空位與無車站點數               |
| `GetCurrentTime`         | 取得目前時間（Asia/Taipei），讓 agent 解析「剛剛」「早上」等相對時間 |

## 設計決策

- **資料同步要可靠**：同步 job 用 `ShouldBeUnique` 避免同時重複執行；HTTP 請求有連線與讀取逾時，失敗自動重試；job 本身也有重試與退避（30 秒、60 秒）；寫入前會檢查 API 回傳格式，異常就中止，不寫入錯誤資料。
- **寫入一致性**：站點 upsert 與快照 insert 包在同一個 transaction 裡，每 500 筆一批寫入。
- **時序資料管理**：快照表建立 `(bike_station_id, recorded_at)` 複合索引，透過 `MassPrunable` 每天自動清除 7 天前的資料，控制資料量。
- **地理查詢**：先用經緯度 bounding box 在資料庫篩出候選站點，再用 haversine 公式計算實際距離，避免全表計算。
- **Agent 不猜答案**：system prompt 要求 agent 一律透過工具查資料，並說明資料的更新時間；每個工具都會驗證參數，並以 JSON Schema 描述給模型。
- **SSE 串流回應**：聊天 API 用 `response()->eventStream()` 逐一推送 agent 的工具呼叫、工具結果與文字片段，畫面即時顯示 agent 正在做什麼。因為 API key 放在 POST body，前端不用只支援 GET 的 `EventSource`，改用 `fetch` 讀取串流。驗證錯誤在串流開始前以 422 回傳；串流中途供應商失敗時，送出 `error` 事件。
- **API key 不落地**：使用者的 API key 只在送出請求時傳到伺服器、轉發給 AI 供應商，伺服器不儲存。使用者可選擇存在自己的瀏覽器（localStorage）。聊天 API 另有 rate limit（每分鐘 20 次）。

## 技術棧

- **後端**：PHP 8.3+、Laravel 13、Laravel AI SDK、Queue、Scheduler
- **前端**：Vue 3、TypeScript、Inertia.js、Tailwind CSS 4、Vite
- **資料庫**：SQLite（預設）／MySQL
- **品質**：PHPUnit、PHPStan（Larastan）、Laravel Pint、vue-tsc、GitHub Actions CI、Dependabot

## 本機執行

需求：PHP 8.3+、Composer、Node.js 22+

```bash
git clone https://github.com/gaaary26/ai-assistant.git
cd ai-assistant

# 安裝相依套件、建立 .env、產生 key、執行 migration、建置前端
composer setup

# 先同步一次站點資料
php artisan youbike:sync

# 啟動開發環境
composer run dev
```

要持續自動同步資料，需同時執行排程與 queue worker（若 `composer run dev` 未包含）：

```bash
php artisan schedule:work
php artisan queue:work
```

開啟 <http://localhost:8000/tools>，選擇 AI 供應商並貼上自己的 API key 即可使用。

使用 Laravel Sail（Docker）：

```bash
php artisan sail:install   # 第一次使用時產生 compose.yaml
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan youbike:sync
```

### 環境變數

| 變數                    | 說明                           | 預設值                 |
| ----------------------- | ------------------------------ | ---------------------- |
| `KAOHSIUNG_YOUBIKE_URL` | 高雄 YouBike 開放資料 API 網址 | 高雄市政府開放資料平台 |
| `DB_CONNECTION`         | 資料庫                         | `sqlite`               |
| `QUEUE_CONNECTION`      | Queue driver                   | `database`             |

## 測試

```bash
# 完整檢查：格式、靜態分析、前端型別、測試（與 CI 相同）
composer ci:check

# 只跑測試
php artisan test
```

每個 AI 工具、同步 job、快照清除、controller 都有對應的測試。

## Roadmap

- [x] 改用 SSE 串流回應
- [ ] 歷史趨勢的彙總改在 SQL 層完成，評估改用 TimescaleDB continuous aggregate
- [ ] Python 預測服務：預測站點下一小時是否會沒車，作為新的 agent 工具
- [ ] 正式環境用的 Dockerfile／Docker Compose（app、queue worker、scheduler、DB）
- [ ] 部署線上 Demo

## 資料來源

站點資料來自[高雄市政府開放資料平台](https://data.kcg.gov.tw/)的 YouBike 即時資料，資料更新頻率以官方為準。
