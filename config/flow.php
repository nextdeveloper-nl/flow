<?php
return [
    'scopes'    =>  [
        'global' => [
            //  Dont do this here because it makes infinite loop with user object.
            '\NextDeveloper\IAM\Database\Scopes\AuthorizationScope',
            '\NextDeveloper\Commons\Database\GlobalScopes\LimitScope',
        ]
    ],

    //  Catalog of reusable pipeline templates for the "start with a template" flow.
    //  PipelinesService::createFromTemplate() reads this to create a real Pipeline + Stages
    //  for the current account. No DB column exists for icon/template metadata, so this
    //  config array is the single source of truth (also consumed by the frontend picker).
    'pipeline_templates' => [
        'b2b-sales' => [
            'name'          => 'B2B Sales',
            'description'   => 'Standard outbound / inbound sales flow from first contact to close.',
            'icon'          => '🤝',
            'campaign_type' => 'sales',
            'kind'          => 'sales',
            'stages'        => [
                ['name' => 'Lead',          'color' => '#94a3b8', 'probability' => 10,  'sla_days' => 7,  'is_won' => false, 'is_lost' => false, 'description' => 'Initial inquiry or inbound contact. Not yet qualified.'],
                ['name' => 'Qualified',     'color' => '#60a5fa', 'probability' => 30,  'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Lead confirmed to match your ideal customer profile.'],
                ['name' => 'Proposal Sent', 'color' => '#f59e0b', 'probability' => 60,  'sla_days' => 10, 'is_won' => false, 'is_lost' => false, 'description' => 'Formal proposal or quote delivered to the prospect.'],
                ['name' => 'Negotiation',   'color' => '#f97316', 'probability' => 80,  'sla_days' => 7,  'is_won' => false, 'is_lost' => false, 'description' => 'Pricing and terms are actively being discussed.'],
                ['name' => 'Contract Sent', 'color' => '#a78bfa', 'probability' => 90,  'sla_days' => 5,  'is_won' => false, 'is_lost' => false, 'description' => 'Contract is out for signature, deal nearly closed.'],
                ['name' => 'Won',           'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Deal closed successfully.'],
                ['name' => 'Lost',          'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Opportunity did not convert.'],
            ],
        ],

        'customer-onboarding' => [
            'name'          => 'Customer onboarding',
            'description'   => 'From handoff to a live customer: kickoff, setup, training and go-live.',
            'icon'          => '🚀',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'Handoff',     'color' => '#94a3b8', 'probability' => 0, 'sla_days' => 3, 'is_won' => false, 'is_lost' => false, 'description' => 'Sales hands the signed customer over to onboarding.'],
                ['name' => 'Kickoff',     'color' => '#60a5fa', 'probability' => 0, 'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'Kickoff with the customer is planned or held.'],
                ['name' => 'Setup',       'color' => '#f59e0b', 'probability' => 0, 'sla_days' => 21, 'is_won' => false, 'is_lost' => false, 'is_work_start' => true, 'description' => 'The customer account and integrations are being set up.'],
                ['name' => 'Training',    'color' => '#818cf8', 'probability' => 0, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'The customer team is being trained.'],
                ['name' => 'Go-live',     'color' => '#f97316', 'probability' => 0, 'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'Final checks and switch to live use.'],
                ['name' => 'Success',     'color' => '#22c55e', 'probability' => 0, 'sla_days' => null, 'is_won' => true, 'is_lost' => false, 'description' => 'The customer is live.'],
                ['name' => 'Fail',        'color' => '#ef4444', 'probability' => 0, 'sla_days' => null, 'is_won' => false, 'is_lost' => true, 'description' => 'The onboarding was stopped or the customer left.'],
            ],
        ],

        'support-tracking' => [
            'name'          => 'Support / Issue Tracking',
            'description'   => 'Customer support and bug tracking workflow from report to resolution.',
            'icon'          => '🎧',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'New',              'color' => '#94a3b8', 'probability' => 0,   'sla_days' => 1, 'is_won' => false, 'is_lost' => false, 'description' => 'Ticket received, not yet assigned.'],
                ['name' => 'Assigned',         'color' => '#60a5fa', 'probability' => 20,  'sla_days' => 1, 'is_won' => false, 'is_lost' => false, 'description' => 'Ticket assigned to an agent or team.'],
                ['name' => 'In Progress',      'color' => '#f59e0b', 'probability' => 50,  'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'Actively being worked on.'],
                ['name' => 'Pending Customer', 'color' => '#f97316', 'probability' => 60,  'sla_days' => 3, 'is_won' => false, 'is_lost' => false, 'description' => 'Waiting on a response or action from the customer.'],
                ['name' => 'Resolved',         'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Issue has been resolved.'],
                ['name' => 'Closed',           'color' => '#6b7280', 'probability' => 100, 'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Ticket closed and archived.'],
            ],
        ],

        'email-marketing' => [
            'name'          => 'Email Marketing Campaign',
            'description'   => '3-email spaced playbook spread over two weeks to get replies without annoying prospects.',
            'icon'          => '📧',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'Email 1 — Initial Outreach',    'color' => '#6366f1', 'probability' => 10, 'sla_days' => 4,  'is_won' => false, 'is_lost' => false, 'description' => 'Day 1. Lead with a strong value proposition, target a specific pain point, and end with a low-friction CTA.'],
                ['name' => 'Email 2 — Value-Add Follow-up', 'color' => '#f59e0b', 'probability' => 30, 'sla_days' => 6,  'is_won' => false, 'is_lost' => false, 'description' => 'Day 4–5. Add a case study, new resource, or relevant insight. Do not just "check in." Send in the same thread.'],
                ['name' => 'Email 3 — Soft Breakup',        'color' => '#f97316', 'probability' => 50, 'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Day 9–11. Pivot the angle — ask if you should follow up next quarter or confirm you are speaking to the right person.'],
                ['name' => 'Cooldown',                      'color' => '#6b7280', 'probability' => 0,  'sla_days' => 90, 'is_won' => false, 'is_lost' => false, 'description' => 'Waiting period before re-engaging. Do not contact the prospect during this stage. Revisit after the SLA expires.'],
            ],
        ],

        'lead-nurture' => [
            'name'          => 'Lead Nurture / Drip',
            'description'   => 'Automated nurture sequence that warms up a new lead until they are sales-ready.',
            'icon'          => '🌱',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'New Lead',             'color' => '#94a3b8', 'probability' => 10,  'sla_days' => 1, 'is_won' => false, 'is_lost' => false, 'description' => 'Lead just entered the funnel via form fill, download, or signup.'],
                ['name' => 'Welcome / Delivered',  'color' => '#60a5fa', 'probability' => 20,  'sla_days' => 2, 'is_won' => false, 'is_lost' => false, 'description' => 'Deliver the requested content or welcome message immediately.'],
                ['name' => 'Nurture Content',      'color' => '#818cf8', 'probability' => 35,  'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'Send related educational content to build trust.'],
                ['name' => 'Case Study / Proof',   'color' => '#f59e0b', 'probability' => 50,  'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'Share a relevant case study or social proof.'],
                ['name' => 'Sales-Qualified',      'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Lead meets scoring threshold and is handed to sales.'],
                ['name' => 'Disqualified',         'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Lead unsubscribed, went cold, or does not fit ICP.'],
            ],
        ],

        'product-launch' => [
            'name'          => 'Product Launch',
            'description'   => 'Go-to-market flow for launching a new product or feature.',
            'icon'          => '📣',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'Strategy & Brief',      'color' => '#94a3b8', 'probability' => 100, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Define goal, audience, offer, channels, and KPIs.'],
                ['name' => 'Teaser / Pre-launch',   'color' => '#60a5fa', 'probability' => 100, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Build anticipation across channels ahead of launch day.'],
                ['name' => 'Launch Day',            'color' => '#f59e0b', 'probability' => 100, 'sla_days' => 1,  'is_won' => false, 'is_lost' => false, 'description' => 'Publish assets and go live across all channels.'],
                ['name' => 'Post-launch Follow-up', 'color' => '#f97316', 'probability' => 100, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Follow up with early users, press, and partners.'],
                ['name' => 'Optimization / Upsell', 'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Monitor performance and expand to upsell/cross-sell.'],
                ['name' => 'Shelved',               'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Launch postponed or cancelled.'],
            ],
        ],

        'win-back' => [
            'name'          => 'Win-back / Re-engagement',
            'description'   => 'Re-activate stalled deals or cold contacts before writing them off.',
            'icon'          => '🪃',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'Stalled / Cold Detected',  'color' => '#94a3b8', 'probability' => 10,  'sla_days' => 30, 'is_won' => false, 'is_lost' => false, 'description' => 'Deal or contact inactive past SLA threshold, flagged for win-back.'],
                ['name' => 'Re-engagement Outreach',   'color' => '#60a5fa', 'probability' => 25,  'sla_days' => 7,  'is_won' => false, 'is_lost' => false, 'description' => 'Personalized email, exec touch, or incentive sent.'],
                ['name' => 'Response Check',           'color' => '#f59e0b', 'probability' => 40,  'sla_days' => 5,  'is_won' => false, 'is_lost' => false, 'description' => 'Waiting on an open/click/reply signal.'],
                ['name' => 'Reactivated',              'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Contact re-engaged and back in an active pipeline.'],
                ['name' => 'Closed Lost',              'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'No response after win-back attempts; archive.'],
            ],
        ],

        'webinar-campaign' => [
            'name'          => 'Webinar Campaign',
            'description'   => 'Promote, run, and follow up on a lead-generating webinar or online event.',
            'icon'          => '🎥',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'Promotion',           'color' => '#94a3b8', 'probability' => 100, 'sla_days' => 21, 'is_won' => false, 'is_lost' => false, 'description' => 'Multi-channel promotion begins ~4 weeks out (email, social, ads, partners).'],
                ['name' => 'Registered',          'color' => '#60a5fa', 'probability' => 100, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Prospect registered for the webinar.'],
                ['name' => 'Pre-event Nurture',   'color' => '#818cf8', 'probability' => 100, 'sla_days' => 7,  'is_won' => false, 'is_lost' => false, 'description' => 'Reminders and agenda teasers before the event.'],
                ['name' => 'Attended / No-show',  'color' => '#f59e0b', 'probability' => 100, 'sla_days' => 1,  'is_won' => false, 'is_lost' => false, 'description' => 'Event delivered live; engagement signals captured.'],
                ['name' => 'Hot Follow-up',       'color' => '#22c55e', 'probability' => 100, 'sla_days' => 3,  'is_won' => true,  'is_lost' => false, 'description' => 'High-intent attendee routed to sales within 24-48h.'],
                ['name' => 'Cold Follow-up',      'color' => '#6b7280', 'probability' => 0,   'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'No-show or low-engagement contact pushed into general nurture.'],
            ],
        ],

        'cart-abandonment' => [
            'name'          => 'Cart Abandonment Recovery',
            'description'   => 'Recover lost e-commerce sales from shoppers who abandoned checkout.',
            'icon'          => '🛒',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'Cart Abandoned',  'color' => '#94a3b8', 'probability' => 10,  'sla_days' => 1, 'is_won' => false, 'is_lost' => false, 'description' => 'Checkout started but not completed; wait period before first touch.'],
                ['name' => 'Reminder 1',      'color' => '#60a5fa', 'probability' => 20,  'sla_days' => 1, 'is_won' => false, 'is_lost' => false, 'description' => 'Cart reminder with item details and social proof.'],
                ['name' => 'Reminder 2',      'color' => '#f59e0b', 'probability' => 35,  'sla_days' => 2, 'is_won' => false, 'is_lost' => false, 'description' => 'Follow-up for opens/clicks that did not convert.'],
                ['name' => 'Incentive Offer', 'color' => '#f97316', 'probability' => 50,  'sla_days' => 2, 'is_won' => false, 'is_lost' => false, 'description' => 'Discount or loyalty-aware incentive, capped at 3 emails total.'],
                ['name' => 'Recovered',       'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Customer completed the purchase.'],
                ['name' => 'Expired',         'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Cart expired unrecovered.'],
            ],
        ],

        'abm-campaign' => [
            'name'          => 'Account-Based Marketing',
            'description'   => 'Coordinated sales + marketing push targeting a specific named account.',
            'icon'          => '🎯',
            'campaign_type' => 'marketing',
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'Target Account Selected',    'color' => '#94a3b8', 'probability' => 10,  'sla_days' => 7,  'is_won' => false, 'is_lost' => false, 'description' => 'Account identified and added to the target list.'],
                ['name' => 'Awareness',                  'color' => '#60a5fa', 'probability' => 25,  'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Personalized ads and content introduce the account to your brand.'],
                ['name' => 'Consideration / Engagement', 'color' => '#818cf8', 'probability' => 45,  'sla_days' => 21, 'is_won' => false, 'is_lost' => false, 'description' => 'Direct outreach, webinars, and targeted content build trust.'],
                ['name' => 'Pipeline Acceleration',      'color' => '#f59e0b', 'probability' => 70,  'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Sales and marketing coordinate to move an open opportunity forward.'],
                ['name' => 'Closed Won / Expansion',     'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Account converted; expansion or upsell motion begins.'],
                ['name' => 'Closed Lost',                'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Account disengaged or chose a competitor.'],
            ],
        ],

        'event-planning' => [
            'name'          => 'Event Planning',
            'description'   => 'Operational flow for planning and running a company event, from concept to wrap-up.',
            'icon'          => '🎪',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'Concept & Budget',        'color' => '#94a3b8', 'probability' => 100, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Define event goals, format, and budget approval.'],
                ['name' => 'Venue & Vendors Booked',  'color' => '#60a5fa', 'probability' => 100, 'sla_days' => 21, 'is_won' => false, 'is_lost' => false, 'description' => 'Venue, catering, and key vendors confirmed.'],
                ['name' => 'Invitations & Promotion', 'color' => '#818cf8', 'probability' => 100, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Invites sent and event promoted across channels.'],
                ['name' => 'Logistics Confirmed',     'color' => '#f59e0b', 'probability' => 100, 'sla_days' => 7,  'is_won' => false, 'is_lost' => false, 'description' => 'Run-of-show, staffing, and materials finalized.'],
                ['name' => 'Event Day',               'color' => '#f97316', 'probability' => 100, 'sla_days' => 1,  'is_won' => false, 'is_lost' => false, 'description' => 'Event is live; on-site execution and coordination.'],
                ['name' => 'Wrapped Up',              'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Event complete; post-event report and follow-ups sent.'],
                ['name' => 'Cancelled',               'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Event postponed or cancelled before execution.'],
            ],
        ],
        // Blank starting points, one per kind (leo4#1241). Not offered on the campaign path.
        'software-implementation' => [
            'name'          => 'Software implementation',
            'description'   => 'Discovery to launch for a software or integration project.',
            'icon'          => '💻',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'Discovery',   'color' => '#94a3b8', 'probability' => 0, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'Requirements and scope are being gathered.'],
                ['name' => 'Design',      'color' => '#60a5fa', 'probability' => 0, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'is_work_start' => true, 'description' => 'The solution is being designed.'],
                ['name' => 'Build',       'color' => '#f59e0b', 'probability' => 0, 'sla_days' => 30, 'is_won' => false, 'is_lost' => false, 'description' => 'The solution is being built.'],
                ['name' => 'Test',        'color' => '#a78bfa', 'probability' => 0, 'sla_days' => 14, 'is_won' => false, 'is_lost' => false, 'description' => 'The solution is being tested.'],
                ['name' => 'Launch',      'color' => '#f97316', 'probability' => 0, 'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'Release and handover to the customer.'],
                ['name' => 'Success',     'color' => '#22c55e', 'probability' => 0, 'sla_days' => null, 'is_won' => true, 'is_lost' => false, 'description' => 'Launched and accepted.'],
                ['name' => 'Fail',        'color' => '#ef4444', 'probability' => 0, 'sla_days' => null, 'is_won' => false, 'is_lost' => true, 'description' => 'The project was stopped.'],
            ],
        ],

        'consulting-engagement' => [
            'name'          => 'Consulting engagement',
            'description'   => 'A client engagement from discovery to a closed deliverable.',
            'icon'          => '🧭',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'Discovery',   'color' => '#94a3b8', 'probability' => 0, 'sla_days' => 10, 'is_won' => false, 'is_lost' => false, 'description' => 'The client situation and goals are being understood.'],
                ['name' => 'Planning',    'color' => '#60a5fa', 'probability' => 0, 'sla_days' => 10, 'is_won' => false, 'is_lost' => false, 'description' => 'Scope, plan and team are agreed.'],
                ['name' => 'Delivery',    'color' => '#f59e0b', 'probability' => 0, 'sla_days' => 30, 'is_won' => false, 'is_lost' => false, 'is_work_start' => true, 'description' => 'The work is being delivered.'],
                ['name' => 'Review',      'color' => '#a78bfa', 'probability' => 0, 'sla_days' => 7, 'is_won' => false, 'is_lost' => false, 'description' => 'The client reviews the results.'],
                ['name' => 'Close',       'color' => '#f97316', 'probability' => 0, 'sla_days' => 5, 'is_won' => false, 'is_lost' => false, 'description' => 'Final report, invoice and handover.'],
                ['name' => 'Success',     'color' => '#22c55e', 'probability' => 0, 'sla_days' => null, 'is_won' => true, 'is_lost' => false, 'description' => 'Delivered and accepted.'],
                ['name' => 'Fail',        'color' => '#ef4444', 'probability' => 0, 'sla_days' => null, 'is_won' => false, 'is_lost' => true, 'description' => 'The engagement ended without delivery.'],
            ],
        ],

        'simple-board' => [
            'name'          => 'Simple',
            'description'   => 'Four columns for small projects: to do, doing, success and fail.',
            'icon'          => '✅',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'To do',       'color' => '#94a3b8', 'probability' => 0, 'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Not started yet.'],
                ['name' => 'Doing',       'color' => '#f59e0b', 'probability' => 0, 'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'is_work_start' => true, 'description' => 'Being worked on.'],
                ['name' => 'Success',     'color' => '#22c55e', 'probability' => 0, 'sla_days' => null, 'is_won' => true, 'is_lost' => false, 'description' => 'Finished.'],
                ['name' => 'Fail',        'color' => '#ef4444', 'probability' => 0, 'sla_days' => null, 'is_won' => false, 'is_lost' => true, 'description' => 'Dropped.'],
            ],
        ],

        'blank-sales' => [
            'name'          => 'Blank sales pipeline',
            'description'   => 'Start from three stages and shape the sales process yourself.',
            'icon'          => '📈',
            'campaign_type' => null,
            'kind'          => 'sales',
            'stages'        => [
                ['name' => 'New',  'color' => '#94a3b8', 'probability' => 10,  'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'A new opportunity.'],
                ['name' => 'Won',  'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Deal closed successfully.'],
                ['name' => 'Lost', 'color' => '#ef4444', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => true,  'description' => 'Opportunity did not convert.'],
            ],
        ],
        'blank-marketing' => [
            'name'          => 'Blank marketing pipeline',
            'description'   => 'Start from three stages and shape the campaign steps yourself.',
            'icon'          => '📣',
            'campaign_type' => null,
            'kind'          => 'marketing',
            'stages'        => [
                ['name' => 'New',       'color' => '#94a3b8', 'probability' => 10,  'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'A new prospect.'],
                ['name' => 'Engaged',   'color' => '#60a5fa', 'probability' => 50,  'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'The prospect responded.'],
                ['name' => 'Converted', 'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'The prospect became a lead or customer.'],
            ],
        ],
        'blank-project' => [
            'name'          => 'Blank project',
            'description'   => 'To do, in progress, review and done. Add stages as the project needs them.',
            'icon'          => '🗂️',
            'campaign_type' => null,
            'kind'          => 'project',
            'stages'        => [
                ['name' => 'To do',       'color' => '#94a3b8', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Not started yet.'],
                ['name' => 'In progress', 'color' => '#f59e0b', 'probability' => 50,  'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Being worked on.'],
                ['name' => 'Review',      'color' => '#a78bfa', 'probability' => 80,  'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Waiting for a check before it is done.'],
                ['name' => 'Done',        'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Finished.'],
            ],
        ],
        'blank-custom' => [
            'name'          => 'Blank pipeline',
            'description'   => 'Three neutral stages. Rename and add stages for whatever you track.',
            'icon'          => '🧩',
            'campaign_type' => null,
            'kind'          => 'custom',
            'stages'        => [
                ['name' => 'New',         'color' => '#94a3b8', 'probability' => 0,   'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Just added.'],
                ['name' => 'In progress', 'color' => '#60a5fa', 'probability' => 50,  'sla_days' => null, 'is_won' => false, 'is_lost' => false, 'description' => 'Being handled.'],
                ['name' => 'Done',        'color' => '#22c55e', 'probability' => 100, 'sla_days' => null, 'is_won' => true,  'is_lost' => false, 'description' => 'Finished.'],
            ],
        ],
    ],
];
