<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gatherly API Documentation & Tester</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #6366f1;
            --primary-hover: #4f46e5;
            --bg: #0f172a;
            --card-bg: #1e293b;
            --text: #f8fafc;
            --text-muted: #94a3b8;
            --border: #334155;
            --success: #22c55e;
            --error: #ef4444;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Inter', sans-serif;
        }

        body {
            background-color: var(--bg);
            color: var(--text);
            line-height: 1.6;
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem;
        }

        header {
            margin-bottom: 3rem;
            text-align: center;
        }

        header h1 {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            background: linear-gradient(to right, #818cf8, #c084fc);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        header p {
            color: var(--text-muted);
            font-size: 1.1rem;
        }

        .base-url {
            display: inline-block;
            background: var(--card-bg);
            padding: 0.5rem 1rem;
            border-radius: 0.5rem;
            border: 1px solid var(--border);
            margin-top: 1rem;
            font-family: monospace;
            color: var(--primary);
        }

        .grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 2rem;
        }

        @media (max-width: 968px) {
            .grid {
                grid-template-columns: 1fr;
            }
        }

        .section-title {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .card {
            background: var(--card-bg);
            border-radius: 1rem;
            padding: 1.5rem;
            border: 1px solid var(--border);
            margin-bottom: 1.5rem;
            transition: transform 0.2s;
        }

        .endpoint-card:hover {
            transform: translateY(-2px);
            border-color: var(--primary);
        }

        .method {
            display: inline-block;
            padding: 0.2rem 0.6rem;
            border-radius: 0.4rem;
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            margin-right: 0.5rem;
        }

        .method-get { background: #0ea5e9; color: #fff; }
        .method-post { background: #22c55e; color: #fff; }
        .method-put { background: #f59e0b; color: #fff; }
        .method-delete { background: #ef4444; color: #fff; }

        .path {
            font-family: monospace;
            font-weight: 500;
            color: var(--text);
        }

        .description {
            margin-top: 0.5rem;
            font-size: 0.9rem;
            color: var(--text-muted);
        }

        /* Tester Styles */
        .tester-container {
            position: sticky;
            top: 2rem;
        }

        .input-group {
            margin-bottom: 1rem;
        }

        .input-group label {
            display: block;
            margin-bottom: 0.5rem;
            font-size: 0.85rem;
            font-weight: 500;
            color: var(--text-muted);
        }

        input, select, textarea {
            width: 100%;
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 0.5rem;
            padding: 0.75rem;
            color: var(--text);
            font-size: 0.9rem;
            outline: none;
        }

        input:focus, select:focus, textarea:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.2);
        }

        button {
            width: 100%;
            background: var(--primary);
            color: white;
            border: none;
            padding: 0.75rem;
            border-radius: 0.5rem;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }

        button:hover {
            background: var(--primary-hover);
        }

        .response-area {
            margin-top: 1.5rem;
        }

        pre {
            background: var(--bg);
            padding: 1rem;
            border-radius: 0.5rem;
            border: 1px solid var(--border);
            overflow-x: auto;
            font-size: 0.85rem;
            max-height: 400px;
        }

        .status-badge {
            display: inline-block;
            padding: 0.2rem 0.5rem;
            border-radius: 0.3rem;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }

        .badge-success { background: rgba(34, 197, 94, 0.2); color: var(--success); }
        .badge-error { background: rgba(239, 68, 68, 0.2); color: var(--error); }

        .auth-notice {
            font-size: 0.8rem;
            color: var(--text-muted);
            margin-bottom: 1rem;
            background: rgba(99, 102, 241, 0.1);
            padding: 0.5rem;
            border-radius: 0.4rem;
            border-left: 3px solid var(--primary);
        }
    </style>
</head>
<body>
    <div class="container">
        <header>
            <h1>Gatherly API Documentation</h1>
            <p>Interactive documentation and testing suite for the Gatherly Core API</p>
            <div class="base-url" id="base-url-display">https://apiv.gatherly.com.ng</div>
        </header>

        <div class="grid">
            <!-- Documentation Column -->
            <div class="docs-column">
                <h2 class="section-title">Endpoints</h2>
                
                <div class="card endpoint-card" onclick="fillTester('POST', '/auth/login', '{\n  \"email\": \"testuser@example.com\",\n  \"password\": \"Password123!\"\n}')">
                    <span class="method method-post">POST</span>
                    <span class="path">/auth/login</span>
                    <p class="description">Authenticate a user and receive a JWT access token.</p>
                </div>

                <div class="card endpoint-card" onclick="fillTester('POST', '/auth/register', '{\n  \"email\": \"newuser@example.com\",\n  \"password\": \"Password123!\",\n  \"organization_name\": \"My Church\"\n}')">
                    <span class="method method-post">POST</span>
                    <span class="path">/auth/register</span>
                    <p class="description">Register a new organization and administrator account.</p>
                </div>

                <div class="card endpoint-card" onclick="fillTester('GET', '/members', '')">
                    <span class="method method-get">GET</span>
                    <span class="path">/members</span>
                    <p class="description">List all members within your organization. (Auth required)</p>
                </div>

                <div class="card endpoint-card" onclick="fillTester('GET', '/finance/summary', '')">
                    <span class="method method-get">GET</span>
                    <span class="path">/finance/summary</span>
                    <p class="description">Get high-level financial overview for the organization. (Auth required)</p>
                </div>

                <div class="card endpoint-card" onclick="fillTester('GET', '/ai/attendanceSummary', '')">
                    <span class="method method-get">GET</span>
                    <span class="path">/ai/attendanceSummary</span>
                    <p class="description">Generate AI-driven insights about attendance trends. (Auth required)</p>
                </div>

                <div class="card endpoint-card" onclick="fillTester('GET', '/health', '')">
                    <span class="method method-get">GET</span>
                    <span class="path">/health</span>
                    <p class="description">API Health Check.</p>
                </div>
            </div>

            <!-- Tester Column -->
            <div class="tester-column">
                <div class="tester-container">
                    <h2 class="section-title">API Tester</h2>
                    <div class="card">
                        <div class="auth-notice">
                            Note: For authenticated routes, first use <b>/auth/login</b> to get a token, then paste it in the Authorization field.
                        </div>

                        <div class="input-group">
                            <label>Method & Endpoint</label>
                            <div style="display: flex; gap: 0.5rem;">
                                <select id="test-method" style="flex: 0 0 100px;">
                                    <option value="GET">GET</option>
                                    <option value="POST">POST</option>
                                    <option value="PUT">PUT</option>
                                    <option value="DELETE">DELETE</option>
                                </select>
                                <input type="text" id="test-path" placeholder="/auth/login">
                            </div>
                        </div>

                        <div class="input-group">
                            <label>Authorization (Bearer Token)</label>
                            <input type="text" id="test-auth" placeholder="Paste JWT token here...">
                        </div>

                        <div class="input-group">
                            <label>Request Body (JSON)</label>
                            <textarea id="test-body" rows="6" placeholder='{"key": "value"}'></textarea>
                        </div>

                        <button id="send-btn">Send Request</button>

                        <div class="response-area" id="response-container" style="display: none;">
                            <div id="status-line"></div>
                            <pre id="response-body"></pre>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const baseUrl = 'https://apiv.gatherly.com.ng';
        // Use relative URL for local testing if needed
        const localBaseUrl = window.location.origin + window.location.pathname.split('/').slice(0, -1).join('/') + '/api';

        function fillTester(method, path, body) {
            document.getElementById('test-method').value = method;
            document.getElementById('test-path').value = path;
            document.getElementById('test-body').value = body;
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        document.getElementById('send-btn').addEventListener('click', async () => {
            const method = document.getElementById('test-method').value;
            const path = document.getElementById('test-path').value;
            const auth = document.getElementById('test-auth').value;
            const bodyText = document.getElementById('test-body').value;
            
            const responseContainer = document.getElementById('response-container');
            const statusLine = document.getElementById('status-line');
            const responseBody = document.getElementById('response-body');

            responseContainer.style.display = 'block';
            responseBody.innerText = 'Loading...';
            statusLine.innerHTML = '';

            try {
                const headers = {
                    'Content-Type': 'application/json'
                };
                if (auth) {
                    headers['Authorization'] = `Bearer ${auth}`;
                }

                const options = {
                    method,
                    headers
                };

                if (method !== 'GET' && bodyText) {
                    options.body = bodyText;
                }

                // Determine URL to use. If path starts with /api/, remove it as we add it back.
                const cleanPath = path.startsWith('/api') ? path.substring(4) : path;
                const url = `${window.location.origin}${window.location.pathname.split('/').slice(0, -1).join('/')}${cleanPath}`;

                const startTime = performance.now();
                const response = await fetch(url, options);
                const endTime = performance.now();
                const duration = Math.round(endTime - startTime);

                const data = await response.json();
                
                const statusClass = response.ok ? 'badge-success' : 'badge-error';
                statusLine.innerHTML = `<span class="status-badge ${statusClass}">${response.status} ${response.statusText}</span> <span style="font-size: 0.8rem; color: var(--text-muted)">${duration}ms</span>`;
                
                responseBody.innerText = JSON.stringify(data, null, 2);

                // Auto-fill token if login successful
                if (path === '/auth/login' && data.status && data.data.access_token) {
                    document.getElementById('test-auth').value = data.data.access_token;
                }

            } catch (err) {
                statusLine.innerHTML = `<span class="status-badge badge-error">Error</span>`;
                responseBody.innerText = err.message;
            }
        });
    </script>
</body>
</html>
