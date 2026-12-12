<?php

/*
| Legal pages (/terms-of-service and /privacy-policy), rendered by HomeController.
| Each section: id (anchor), title, paragraphs[] and optional items[]. Plain text (the controller escapes it).
| :fee is the formatted price per number (e.g. R$ 0.10); :limits is the sentence with the active minimum and cap (site.pricing.limits_*), or empty.
*/
return [
    'on_this_page' => 'On this page',
    'summary_title' => 'Plain-language summary',
    'summary_note' => 'The summary helps, but the full text below is what applies.',
    'back_top' => 'Back to top',
    'contact_title' => 'Still have questions?',
    'contact_text' => 'Talk to our support team. We reply in order of arrival.',
    'contact_cta' => 'Contact support',
    'see_also' => 'See also',

    'terms' => [
        'meta_title' => 'Terms of service | Entre Amigos Rifa',
        'meta_description' => 'Rules for creating and joining raffles among friends on Entre Amigos Rifa: sign-up, fee, payments, draw, cancellation and refunds.',
        'eyebrow' => 'Legal',
        'title' => 'Terms of service',
        'intro' => 'By creating an organizer account or joining a raffle among friends on Entre Amigos Rifa, you confirm you have read and accepted these terms.',
        'summary' => [
            ['icon' => 'bi-person-check', 'text' => 'Only people aged 18 or over can create or join raffles.'],
            ['icon' => 'bi-cash-coin', 'text' => 'No subscription: the organizer pays :fee per number, once, to publish the raffle.'],
            ['icon' => 'bi-wallet2', 'text' => 'We never receive, hold or transfer ticket money: payments go straight to the organizer’s Mercado Pago or Asaas account.'],
            ['icon' => 'bi-people', 'text' => 'Only join raffles run by people you know and trust. The organizer sets the draw rules.'],
        ],
        'sections' => [
            [
                'id' => 'cadastro',
                'title' => 'Sign-up',
                'paragraphs' => [
                    'Once registered, users can create and/or join raffles among friends to raise funds for social or personal causes.',
                    'You must be at least 18 years old to use Entre Amigos Rifa. Users agree to follow these terms, or their account may be suspended temporarily or permanently, preventing them from joining raffles.',
                ],
            ],
            [
                'id' => 'taxas',
                'title' => 'Fees',
                'paragraphs' => [
                    'A fee of :fee is charged per number generated in the system, paid once by the organizer to publish the raffle. :limits There is no subscription, and nothing is deducted from what the organizer receives for the numbers sold.',
                    'The platform fee is the only amount Entre Amigos Rifa receives. The organizer pays it separately, and it never comes out of participants’ money.',
                    'Payments for numbers are processed by the payment provider the organizer chooses (Mercado Pago or Asaas). Their fees follow the terms of each organizer’s account.',
                ],
            ],
            [
                'id' => 'recebimento',
                'title' => 'Receiving payments: the platform holds no money',
                'paragraphs' => [
                    'Entre Amigos Rifa is only a tool for organizing raffles. It is not a bank, payment institution or financial intermediary, and it does not receive, keep, hold, take custody of or transfer any amount paid for numbers.',
                    'When a participant pays, by Pix or any other method, the payment goes straight to the organizer’s Mercado Pago or Asaas account, which the organizer connected to the platform. The money never passes through an Entre Amigos Rifa account, so the platform cannot block, hold, withdraw or release it.',
                    'The platform only checks with the payment provider whether a payment was approved, so it can confirm the participant’s numbers automatically.',
                    'Balance release times, precautionary holds, security reviews, refunds and chargebacks are decided by the payment provider under its agreement with the organizer. Questions about them should be taken up with the organizer or the provider.',
                ],
            ],
            [
                'id' => 'criacao',
                'title' => 'Creating raffles',
                'paragraphs' => [
                    'Any user with an active account can create raffles, provided they follow these terms.',
                    'The information and images used in a raffle are entirely the responsibility of its creator, and Entre Amigos Rifa is not liable for issues arising from taking part in it. Organizers are responsible for complying with the laws that apply to their raffle, including obtaining permits when required.',
                    'Entre Amigos Rifa recommends that everyone only join raffles run by people they know and trust.',
                ],
            ],
            [
                'id' => 'participacao',
                'title' => 'Joining raffles',
                'paragraphs' => [
                    'Anyone aged 18 or over can join the available raffles.',
                    'Entre Amigos Rifa does not mediate disputes between organizers and participants: they must be settled directly between the parties. Entre Amigos Rifa may only suspend, temporarily or permanently, an account or raffle that breaks these terms.',
                ],
            ],
            [
                'id' => 'ganhador',
                'title' => 'Choosing the winner',
                'paragraphs' => [
                    'Winners are chosen according to the organizer’s criteria, shown on the raffle page. That is why we insist: get to know the organizer before buying numbers.',
                    'Entre Amigos Rifa only provides the platform and the raffle management service.',
                ],
            ],
            [
                'id' => 'cancelamento',
                'title' => 'Cancelling a raffle',
                'paragraphs' => [
                    'Entre Amigos Rifa may, without notice, cancel any raffle that breaks one or more of these terms.',
                    'Organizers can cancel their own raffle from its edit screen. Only active raffles can be cancelled; finished ones cannot.',
                ],
            ],
            [
                'id' => 'reembolso',
                'title' => 'Refunds',
                'paragraphs' => [
                    'Numbers are refunded only if the raffle is cancelled. If it was not cancelled, neither the organizer nor Entre Amigos Rifa has to refund participants, whether they bought in person or online.',
                    'Because the money goes straight to the organizer’s account, the organizer is responsible for returning it, in person or through the payment provider (Mercado Pago or Asaas). Entre Amigos Rifa never holds this money, so it does not refund numbers. Refunds do not include fees charged at the time of purchase.',
                ],
            ],
            [
                'id' => 'proibicoes',
                'title' => 'Prohibited',
                'paragraphs' => [],
                'items' => [
                    'Using fake profiles to create raffles with no genuine intention of running them.',
                    'Faking sales to reach the goal artificially.',
                    'Lowering the draw goal after numbers have been sold.',
                    'Offering as a prize, or part of one: sexually explicit content, firearms or replicas, perishable goods, medicines, services, dangerous chemicals, explosives or anything Entre Amigos Rifa considers inappropriate or contrary to these terms or the law.',
                    'Publishing descriptions with prejudiced, offensive or violent content.',
                ],
                'after' => 'Raffles that break any of the items above will be cancelled.',
            ],
            [
                'id' => 'alteracoes',
                'title' => 'Changes to these terms',
                'paragraphs' => [
                    'Entre Amigos Rifa may change these terms at any time to improve the service. We will let users know whenever they change, and you will need to accept them to keep using the platform.',
                ],
            ],
        ],
    ],

    'privacy' => [
        'meta_title' => 'Privacy policy | Entre Amigos Rifa',
        'meta_description' => 'What personal data Entre Amigos Rifa collects, what it is used for, who it is shared with and how to exercise your rights under Brazil’s LGPD.',
        'eyebrow' => 'Legal',
        'title' => 'Privacy policy',
        'intro' => 'Protecting your privacy and personal data is an ongoing commitment at Entre Amigos Rifa. We only collect what we need and handle it in line with Brazil’s General Data Protection Law (Law 13,709/2018, LGPD).',
        'summary' => [
            ['icon' => 'bi-clipboard-check', 'text' => 'We only ask for what the raffle needs: your name, contact and chosen numbers.'],
            ['icon' => 'bi-credit-card-2-front', 'text' => 'Payments go straight to the organizer’s Mercado Pago or Asaas account. We never receive or hold money, and we never store card details.'],
            ['icon' => 'bi-eye', 'text' => 'Organizers see the name and contact of people who reserved numbers in their raffle, to confirm payments and reach the winner.'],
            ['icon' => 'bi-shield-check', 'text' => 'You can ask to access, correct or delete your data at any time.'],
        ],
        'sections' => [
            [
                'id' => 'dados',
                'title' => 'Data we collect',
                'paragraphs' => ['We only collect the data needed to provide the service:'],
                'items' => [
                    'Organizers: name, email, phone, password (stored encrypted), optional profile photo and preferred language.',
                    'Connected payment account (Mercado Pago or Asaas): account ID and access keys granted by the provider itself. We never receive the password to these accounts.',
                    'Participants: name and phone or email given when reserving numbers, and the numbers chosen.',
                    'Payments: the ID and status of each payment (for example, pending or approved), to confirm numbers. We never store card or bank details.',
                    'CPF: when the organizer receives through Asaas, the participant’s CPF is requested on their first Pix and sent straight to Asaas, which requires it to create the charge. We do not store the CPF.',
                    'Raffle content: title, description, draw rules and photos uploaded by the organizer.',
                    'Technical data: IP address, browser information and cookies, to keep you signed in and produce usage statistics.',
                ],
            ],
            [
                'id' => 'finalidades',
                'title' => 'How we use your data',
                'paragraphs' => [],
                'items' => [
                    'Creating and maintaining your account and the raffles you run or join.',
                    'Reserving numbers, confirming payments and announcing draw results.',
                    'Providing support and sending important service notices.',
                    'Preventing fraud and meeting legal obligations.',
                    'Producing usage statistics to improve the platform.',
                ],
            ],
            [
                'id' => 'compartilhamento',
                'title' => 'Who we share it with',
                'paragraphs' => [
                    'We do not sell personal data. We only share what is needed with:',
                ],
                'items' => [
                    'The raffle organizer, who sees the name and contact of people who reserved numbers in their raffle.',
                    'Mercado Pago or Asaas, depending on the account the organizer connected, which process payments. Mercado Pago receives the participant’s name, email and phone; Asaas receives name and CPF. This data is used to create the charge and for the provider’s payment security review. The money stays with these providers and the organizer, never with Entre Amigos Rifa.',
                    'Google Analytics, which produces site usage statistics.',
                    'Hosting and infrastructure providers that keep the service running.',
                    'Public authorities, when required by law or court order.',
                ],
                'after' => 'When we share data, we require these partners to provide adequate security guarantees and comply with the LGPD.',
            ],
            [
                'id' => 'retencao',
                'title' => 'How long we keep it',
                'paragraphs' => [
                    'We keep data for as long as needed for the purpose it was collected for, or for the period required by law. After that, it is deleted or anonymized.',
                ],
            ],
            [
                'id' => 'direitos',
                'title' => 'Your rights',
                'paragraphs' => ['Under the LGPD, you can ask at any time for:'],
                'items' => [
                    'Confirmation that we process your data, and access to it.',
                    'Correction of incomplete, inaccurate or outdated data.',
                    'Anonymization, blocking or deletion of unnecessary data.',
                    'Portability of your data to another provider.',
                    'Information about who we share your data with.',
                    'Withdrawal of consent, when consent is the basis for processing.',
                ],
                'after' => 'Send your request through our support channel. We will reply as soon as possible, within the time the law requires.',
            ],
            [
                'id' => 'seguranca',
                'title' => 'Security',
                'paragraphs' => [
                    'We take technical and organizational measures to protect your data from unauthorized access, loss or alteration. Only people who need the data for their work can access it, under a duty of confidentiality.',
                ],
            ],
            [
                'id' => 'cookies',
                'title' => 'Cookies',
                'paragraphs' => [
                    'We use our own cookies to keep you signed in and remember your preferences, and Google Analytics cookies to understand how the site is used. You can block or delete cookies in your browser settings, but some features, such as signing in, may stop working.',
                ],
            ],
            [
                'id' => 'menores',
                'title' => 'Minors',
                'paragraphs' => [
                    'The service is intended for people aged 18 or over. We do not knowingly collect data from minors.',
                ],
            ],
            [
                'id' => 'alteracoes',
                'title' => 'Changes to this policy',
                'paragraphs' => [
                    'We may update this policy as the law or the service changes. Any change will be published on the site and, when the law requires it, we will ask for your consent.',
                ],
            ],
        ],
    ],
];
