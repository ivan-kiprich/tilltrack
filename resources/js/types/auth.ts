export type User = {
    id: number;
    name: string;
    email: string;
    is_owner: boolean;
};

export type Auth = {
    user: User | null;
};
