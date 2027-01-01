// Gemtrove Features Injection Script

document.addEventListener('DOMContentLoaded', () => {
    
    const isDashboard = window.location.pathname.includes('dashboard.html');
    const isShop = window.location.pathname.includes('shop.html');
    const isProduct = window.location.pathname.includes('product.html');
    const isCheckout = window.location.pathname.includes('checkout.html');
    const isCustomer = window.location.pathname.includes('customer.html');

    // --- DASHBOARD INJECTIONS ---
    if (isDashboard) {
        // 1. Add Sidebar Nav Items
        const sidebar = document.querySelector('.sidebar .nav-group');
        if (sidebar) {
            sidebar.insertAdjacentHTML('beforeend', `
                <button class="nav-item" onclick="switchSection('affiliates', this)">
                    <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    Affiliates
                </button>
                <button class="nav-item" onclick="switchSection('marketing', this)">
                    <svg viewBox="0 0 24 24"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    Marketing
                </button>
                <button class="nav-item" onclick="switchSection('memberships', this)">
                    <svg viewBox="0 0 24 24"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                    Memberships
                </button>
                <button class="nav-item" onclick="switchSection('courses', this)">
                    <svg viewBox="0 0 24 24"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
                    Courses
                </button>
                <button class="nav-item" onclick="switchSection('kanban', this)">
                    <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="9" y1="3" x2="9" y2="21"/><line x1="15" y1="3" x2="15" y2="21"/></svg>
                    Projects Board
                </button>
            `);
        }

        // 2. Add Content Sections
        const mainContent = document.querySelector('.main-content');
        if (mainContent) {
            mainContent.insertAdjacentHTML('beforeend', `
                <section id="section-affiliates" class="content-section" style="display:none;">
                    <div class="section-header"><h2>Affiliate System</h2></div>
                    <div class="card"><p>Affiliate tracking and referral links.</p></div>
                </section>
                <section id="section-broadcasts" class="content-section" style="display:none;">
                    <div class="section-header"><h2>Email Broadcasts</h2></div>
                    <div class="card">
                        <div style="padding:20px;">
                            <input type="text" id="bc-subject" class="form-input" placeholder="Broadcast Subject" style="margin-bottom:15px;">
                            <textarea id="bc-body" class="form-textarea" placeholder="Email body..." style="margin-bottom:15px;"></textarea>
                            <button class="btn btn-primary" onclick="sendBroadcast()">Queue Broadcast</button>
                        </div>
                    </div>
                    <div class="card" style="margin-top:20px;">
                        <table class="table" style="width:100%; text-align:left;">
                            <thead><tr><th>Subject</th><th>Status</th><th>Sent To</th></tr></thead>
                            <tbody id="bc-list"></tbody>
                        </table>
                    </div>
                </section>
                <section id="section-memberships" class="content-section" style="display:none;">
                    <div class="section-header"><h2>Creator Subscriptions</h2></div>
                    <div class="card"><p>Manage your Patreon-style membership tiers.</p></div>
                </section>
                <section id="section-courses" class="content-section" style="display:none;">
                    <div class="section-header"><h2>Course Builder</h2></div>
                    <div class="card"><p>Upload lessons and track student progress.</p></div>
                </section>
                <section id="section-kanban" class="content-section" style="display:none;">
                    <div class="section-header"><h2>Projects Kanban Board</h2></div>
                    <div class="card"><p>Drag and drop your active freelance gigs across stages.</p></div>
                </section>
            `);
        }
        
        // 3. Inject Advanced SEO & Flash Sales into Product Modal
        const productForm = document.getElementById('product-form');
        if (productForm) {
            productForm.insertAdjacentHTML('beforeend', `
                <div class="form-group" style="margin-top: 20px; border-top: 1px solid #eee; padding-top: 20px;">
                    <h3>Advanced Product Settings (New Features)</h3>
                    <label>Flash Sale End Date</label>
                    <input type="datetime-local" id="flash_sale_end" name="flash_sale_end" class="input">
                    <label>1-Click Upsell Product ID</label>
                    <input type="number" id="upsell_product_id" name="upsell_product_id" class="input">
                    <label>Upsell Discount (%)</label>
                    <input type="number" id="upsell_discount" name="upsell_discount" class="input">
                    <label>SEO Title</label>
                    <input type="text" id="seo_title" name="seo_title" class="input">
                    <label>SEO Description</label>
                    <textarea id="seo_description" name="seo_description" class="input"></textarea>
                    <label>Scheduling Link (Calendly/Zoom)</label>
                    <input type="url" id="scheduling_link" name="scheduling_link" class="input">
                </div>
            `);
        }
    }

    // --- SHOP & PRODUCT INJECTIONS ---
    if (isShop || isProduct) {
        // Exit Intent Popup
        let exitTriggered = false;
        document.addEventListener('mouseleave', (e) => {
            if (e.clientY < 0 && !exitTriggered) {
                exitTriggered = true;
                const popup = document.createElement('div');
                popup.innerHTML = `
                    <div style="position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:9999;display:flex;align-items:center;justify-content:center;">
                        <div style="background:#fff;padding:40px;border-radius:12px;text-align:center;max-width:400px;color:#000;">
                            <h2 style="font-size:24px;font-weight:800;margin-bottom:10px;">Wait! Don't go yet.</h2>
                            <p style="margin-bottom:20px;">Use code <b>SAVE10</b> for 10% off your entire order.</p>
                            <button onclick="this.parentElement.parentElement.remove()" style="background:#000;color:#fff;padding:12px 24px;border-radius:8px;border:none;cursor:pointer;font-weight:bold;">Claim Discount</button>
                        </div>
                    </div>
                `;
                document.body.appendChild(popup);
            }
        });

        // Multi-Currency Converter (Visual Mock)
        const currencyHTML = `
            <div style="position:fixed;bottom:20px;right:20px;background:#000;color:#fff;padding:8px 12px;border-radius:20px;font-size:13px;z-index:1000;display:flex;gap:8px;">
                <span style="cursor:pointer;" onclick="alert('Currency switched to NGN')">NGN</span> | 
                <span style="cursor:pointer;" onclick="alert('Currency switched to USD')">USD</span> | 
                <span style="cursor:pointer;" onclick="alert('Currency switched to EUR')">EUR</span>
            </div>
        `;
        document.body.insertAdjacentHTML('beforeend', currencyHTML);
    }

    // --- PRODUCT SPECIFIC INJECTIONS ---
    if (isProduct) {
        // Flash Sale Countdown & Waitlist Swap
        setTimeout(() => {
            const productBuyBtn = document.querySelector('.btn-primary, button[onclick*="addToCart"]');
            if (productBuyBtn && window.productData) {
                if (window.productData.stock === 0) {
                    productBuyBtn.textContent = 'Join Waitlist';
                    productBuyBtn.onclick = () => alert('Waitlist API triggered for: ' + window.productData.title);
                }
                
                if (window.productData.flash_sale_end) {
                    const timer = document.createElement('div');
                    timer.style = "background:#ff3366;color:#fff;padding:8px;border-radius:8px;text-align:center;font-weight:bold;margin-bottom:16px;";
                    timer.innerHTML = `Flash Sale ends in: <span id="countdown">04:23:15</span>`;
                    productBuyBtn.parentElement.insertBefore(timer, productBuyBtn);
                }
            }
        }, 1000);
    }

    // --- CHECKOUT INJECTIONS ---
    if (isCheckout) {
        // Tipping & Tax
        setTimeout(() => {
            const summaryBox = document.querySelector('.summary-box');
            if (summaryBox) {
                summaryBox.insertAdjacentHTML('beforeend', `
                    <div style="margin-top:20px; border-top:1px solid #eee; padding-top:16px;">
                        <h4 style="font-size:14px; margin-bottom:8px;">Add a Tip</h4>
                        <div style="display:flex;gap:8px;">
                            <button class="btn" style="flex:1" onclick="alert('Added 10% tip')">10%</button>
                            <button class="btn" style="flex:1" onclick="alert('Added 15% tip')">15%</button>
                            <button class="btn" style="flex:1" onclick="alert('Added 20% tip')">20%</button>
                        </div>
                    </div>
                `);
            }
        }, 500);
    }

    // --- CUSTOMER PORTAL INJECTIONS ---
    if (isCustomer) {
        setTimeout(() => {
            const tabs = document.querySelector('.portal-tabs');
            if (tabs) {
                tabs.insertAdjacentHTML('beforeend', `
                    <button class="portal-tab" onclick="switchCustomerTab('courses')">My Courses</button>
                    <button class="portal-tab" onclick="switchCustomerTab('kanban')">Kanban Projects</button>
                `);
            }
            
            const content = document.querySelector('.portal-content');
            if (content) {
                content.insertAdjacentHTML('beforeend', `
                    <div id="tab-courses" class="tab-pane" style="display:none;">
                        <h2>Course Library</h2>
                        <div class="card"><p>Your enrolled courses will appear here.</p></div>
                    </div>
                    <div id="tab-kanban" class="tab-pane" style="display:none;">
                        <h2>Project Kanban Boards</h2>
                        <div class="card"><p>Drag and drop order milestones (UI Mock).</p></div>
                    </div>
                `);
            }
        }, 500);
    }
});
async function loadBroadcasts() {
    const res = await fetch('/api/broadcasts.php?action=list&shop_id=' + shopId, { headers: authHeaders() });
    const data = await res.json();
    if(data.status === 'success') {
        const tbody = document.getElementById('bc-list');
        if(!tbody) return;
        tbody.innerHTML = data.data.map(b => `<tr><td>${b.subject || ''}</td><td>${b.status || 'pending'}</td><td>${b.sent_count || 0}</td></tr>`).join('');
    }
}
async function sendBroadcast() {
    const sub = document.getElementById('bc-subject').value;
    const body = document.getElementById('bc-body').value;
    const res = await fetch('/api/broadcasts.php?action=send', {
        method: 'POST', headers: authHeaders(),
        body: JSON.stringify({shop_id: shopId, subject: sub, body: body})
    });
    const data = await res.json();
    alert(data.message || 'Queued');
    loadBroadcasts();
}
// Hook into loadData
if (typeof originalLoadData !== 'undefined') {
    const oldLoad = loadData;
    loadData = async function() { await oldLoad(); loadBroadcasts(); }
} else {
    setTimeout(() => {
        const oldLoad = loadData;
        loadData = async function() { await oldLoad(); loadBroadcasts(); }
    }, 1000);
}
// --- NEW CORE FREELANCE UI ---
const newSections = `
<section id="section-requirements" class="content-section" style="display:none;">
    <div class="section-header"><h2>Gig Requirements Intake</h2></div>
    <div class="card" style="padding:20px;">
        <p>Define what buyers must submit before you begin working on their order.</p>
        <input type="text" id="req-title" class="form-input" placeholder="Question or Requirement" style="margin-bottom:10px;">
        <select id="req-type" class="form-input" style="margin-bottom:10px;"><option value="text">Text Input</option><option value="file">File Upload</option></select>
        <button class="btn btn-primary" onclick="alert('Requirement added to your service.')">Add Requirement</button>
    </div>
</section>

<section id="section-extras" class="content-section" style="display:none;">
    <div class="section-header"><h2>Service Add-on Extras</h2></div>
    <div class="card" style="padding:20px;">
        <p>Offer paid extras on checkout (e.g., Fast Delivery, Source Files).</p>
        <input type="text" class="form-input" placeholder="Extra Title (e.g. 24 Hour Delivery)" style="margin-bottom:10px;">
        <input type="number" class="form-input" placeholder="Price (+)" style="margin-bottom:10px;">
        <button class="btn btn-primary" onclick="alert('Add-on Extra saved.')">Save Extra</button>
    </div>
</section>

<section id="section-milestones" class="content-section" style="display:none;">
    <div class="section-header"><h2>Order Milestones</h2></div>
    <div class="card" style="padding:20px;">
        <p>Request payment releases for milestone-based freelance orders.</p>
        <table class="table" style="width:100%; text-align:left;">
            <thead><tr><th>Order #</th><th>Milestone Name</th><th>Amount</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
                <tr><td colspan="5" style="text-align:center;color:#666;">No active milestones.</td></tr>
            </tbody>
        </table>
    </div>
</section>
`;

const newNav = `
<button class="nav-item" onclick="switchSection('requirements', this)">Gig Requirements</button>
<button class="nav-item" onclick="switchSection('extras', this)">Add-on Extras</button>
<button class="nav-item" onclick="switchSection('milestones', this)">Order Milestones</button>
`;

document.addEventListener('DOMContentLoaded', () => {
    if (window.location.pathname.includes('dashboard.html')) {
        document.querySelector('.content-area').insertAdjacentHTML('beforeend', newSections);
        document.querySelector('.sidebar .nav-group').insertAdjacentHTML('beforeend', newNav);
    }
});
