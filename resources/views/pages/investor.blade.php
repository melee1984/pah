@extends('templates.inside')

@section('title', 'Looking for an investor')
@section('description', 'Explore an investment opportunity with PahatudFood, a Davao-based delivery platform helping local restaurants, merchants, riders, and customers grow together.')

@section('content')
    @include('pages.partials.public-page-header', [
        'title' => 'PahatudFood is looking for an investor.',
        'pageName' => 'Looking for an investor',
        'kicker' => 'Investment opportunity',
        'description' => 'We are seeking funding to improve our delivery platform and help more local restaurants reach customers across Davao.',
    ])

    <section class="public-investor-page">
        <div class="container">
            <div class="public-investor-intro">
                <div class="public-investor-copy">
                    <span class="public-section-kicker">The opportunity</span>
                    <h2>Help us build the next chapter of local delivery.</h2>
                    <p>PahatudFood connects customers with local restaurants and merchants while creating earning opportunities for delivery riders.</p>

                    <div class="public-investor-highlights">
                        <article>
                            <i class="icofont-food-cart" aria-hidden="true"></i>
                            <h3>Local marketplace</h3>
                            <p>One platform supporting restaurants, merchants, and customers.</p>
                        </article>
                        <article>
                            <i class="icofont-fast-delivery" aria-hidden="true"></i>
                            <h3>Delivery network</h3>
                            <p>Reliable local fulfillment backed by community-based riders.</p>
                        </article>
                        <article>
                            <i class="icofont-chart-growth" aria-hidden="true"></i>
                            <h3>Room to grow</h3>
                            <p>An opportunity to expand our reach, products, and partnerships.</p>
                        </article>
                    </div>
                </div>

                <aside class="public-investor-card">
                    <i class="icofont-handshake-deal" aria-hidden="true"></i>
                    <h2>Let’s start a conversation.</h2>
                    <p>Interested in funding PahatudFood? Email our team to discuss our plans.</p>
                    <a class="public-primary-link" href="mailto:info@pahatud.com?subject=PahatudFood%20investment%20inquiry">Contact our team <i class="icofont-arrow-right" aria-hidden="true"></i></a>
                </aside>
            </div>
        </div>
    </section>
@endsection
