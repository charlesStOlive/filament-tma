{{--
    L'invitation dans l'espace des clients (`Notifications\HostedInvitation`).

    @var array $brand
    @var string $intro
    @var string $url  pour choisir son mot de passe
    @var string $loginUrl
    @var string $email
    @var int $expires  la durée du lien, en minutes
--}}
@extends('filament-tma::mail.layout')

@php($text = 'margin: 0 0 14px 0; font-size: 15px; line-height: 23px; color: #1F2937;')

@section('content')
    <p style="{{ $text }}">{{ $intro }}</p>
    <p style="{{ $text }}">{{ __('filament-tma::instances.hosted.invitation.choose', ['minutes' => $expires]) }}</p>

    @include('filament-tma::mail.partials.button', ['url' => $url, 'label' => __('filament-tma::instances.hosted.invitation.button')])

    <p style="{{ $text }}">{{ __('filament-tma::instances.hosted.invitation.code') }}</p>
    <p style="{{ $text }}">{{ __('filament-tma::instances.hosted.invitation.expired') }}</p>

    @include('filament-tma::mail.partials.details', ['rows' => [
        __('filament-tma::instances.hosted.invitation.address') => $loginUrl,
        __('filament-tma::instances.hosted.accounts.email') => $email,
    ]])
@endsection
