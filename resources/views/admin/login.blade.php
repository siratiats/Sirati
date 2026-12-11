@extends('layouts.admin')

@section('html_lang', 'en')
@section('html_dir', 'ltr')
@section('title', 'Admin Login | Siratie')
@section('body_class', 'admin-body admin-login-body')

@section('content')
    <main class="admin-login-shell">
        <section class="admin-login-card" aria-labelledby="admin-login-title">
            <header class="admin-login-brand">
                <span class="admin-brand-mark"><x-admin.icon name="logo" /></span>
                <div>
                    <h1 id="admin-login-title">Admin login</h1>
                    <p class="admin-login-sub">Sign in with an admin account to manage analyses, generated CVs, jobs, content, and leads.</p>
                </div>
            </header>

            @if (session('status'))
                <div class="alert" role="status">{{ session('status') }}</div>
            @endif

            <form method="POST" action="{{ route('admin.login.store') }}" class="admin-login-form">
                @csrf

                <label>
                    Email address
                    <input type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="email" dir="ltr">
                    @error('email') <span class="field-error">{{ $message }}</span> @enderror
                </label>

                <label>
                    Password
                    <input type="password" name="password" required autocomplete="current-password" dir="ltr">
                    @error('password') <span class="field-error">{{ $message }}</span> @enderror
                </label>

                <label class="admin-login-remember">
                    <input type="checkbox" name="remember" value="1">
                    Remember me
                </label>

                <button class="button admin-login-submit" type="submit">Enter admin panel</button>
            </form>
        </section>
    </main>
@endsection
