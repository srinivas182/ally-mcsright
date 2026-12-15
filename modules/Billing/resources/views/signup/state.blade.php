{{-- SU1: the state, from the states RightAlly works in (HQ › IDX coverage › States). Params: $signupStates (code => name), $value. --}}
<label>State
    <select name="state" required autocomplete="address-level1" @error('state') aria-invalid="true" @enderror>
        <option value="">Choose your state</option>
        @foreach ($signupStates ?? [] as $code => $name)
            <option value="{{ $code }}" @selected(strtoupper((string) $value) === $code)>{{ $name }}</option>
        @endforeach
    </select>
    @error('state')<span class="error" role="alert">{{ $message }}</span>@enderror
</label>
